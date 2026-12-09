<?php

namespace App\Http\Controllers;

use App\Models\RenewalCallHistory;
use App\Models\RenewalLead;
use App\Models\User;
use App\Services\RenewalLeadRecycling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class RenewalLeadController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'package' => ['nullable', 'in:expiring_soon'],
            'customer_status' => ['nullable', 'in:active,inactive'],
            'assignment' => ['nullable', 'in:assigned,unassigned'],
            'employee_id' => ['nullable', 'integer'],
        ]);

        $search = trim($filters['q'] ?? '');
        $packageFilter = $filters['package'] ?? '';
        $customerStatusFilter = $filters['customer_status'] ?? '';
        $today = today();
        $canAssign = $this->canAssign($request);

        $query = $this->companyLeads($request)
            ->openForCalling()
            ->whereNull('source_archived_at')
            ->with('assignedUser:id,name')
            ->withCount([
                'packages' => fn (Builder $packages) =>
                    $packages->whereNull('source_removed_at'),
                'callHistories',
            ]);

        if ($search !== '') {
            $match = '%' . $search . '%';

            $query->where(function (Builder $leads) use ($match) {
                $leads->whereLike('name', $match)
                    ->orWhereLike('business_name', $match)
                    ->orWhereLike('phone', $match)
                    ->orWhereLike('phone1', $match)
                    ->orWhereLike('change_number', $match);
            });
        }

        if ($customerStatusFilter === 'active') {
            $query->where('customer_status', '1');
        } elseif ($customerStatusFilter === 'inactive') {
            $query->whereIn('customer_status', ['0', 'inactive']);
        }

        if ($packageFilter === 'expiring_soon') {
            $query->whereHas('packages', function (Builder $packages) use ($today) {
                $packages->whereNull('source_removed_at')
                    ->where('package_status', '1')
                    ->where('start_date', '<=', $today->toDateString())
                    ->whereBetween('expiry_date', [
                        $today->toDateString(),
                        $today->copy()->addDays(30)->toDateString(),
                    ]);
            });
        }

        if (($filters['assignment'] ?? '') === 'assigned') {
            $query->whereNotNull('assigned_to');
        }

        if (($filters['assignment'] ?? '') === 'unassigned') {
            $query->whereNull('assigned_to');
        }

        if ($canAssign && !empty($filters['employee_id'])) {
            $query->where('assigned_to', $filters['employee_id']);
        }

        $employees = $canAssign
            ? User::query()
                ->where('company_id', $this->companyId($request))
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        $assignableEmployees = $canAssign
            ? $this->assignableEmployees($request)->orderBy('name')->get(['id', 'name'])
            : collect();

        $dialedCount = RenewalCallHistory::query()
            ->where('company_id', $this->companyId($request))
            ->whereIn('call_type', ['dialed', 'dial'])
            ->whereIn('renewal_lead_id', (clone $query)->select('renewal_leads.id'))
            ->count();

        $leads = $query->orderBy('name')
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString();

        return view('renewal-leads.index', compact(
            'leads',
            'dialedCount',
            'search',
            'packageFilter',
            'customerStatusFilter',
            'employees',
            'assignableEmployees',
            'canAssign'
        ));
    }

    public function show(Request $request, int $renewalLead): View
    {
        $lead = $this->companyLeads($request)
            ->whereNull('source_archived_at')
            ->findOrFail($renewalLead);

        $packages = $lead->packages()
            ->orderByDesc('expiry_date')
            ->orderByDesc('id')
            ->paginate(25);

        $today = today()->toDateString();

        return view('renewal-leads.show', compact('lead', 'packages', 'today'));
    }

    public function assign(Request $request, int $renewalLead, RenewalLeadRecycling $recycling)
    {
        abort_unless($this->canAssign($request), 403);

        $validated = $request->validate([
            'assigned_to' => ['required', 'integer'],
        ]);

        $employee = $this->assignableEmployees($request)
            ->findOrFail($validated['assigned_to']);

        $error = DB::transaction(function () use ($request, $renewalLead, $employee, $recycling): ?string {
            $lead = $this->companyLeads($request)
                ->whereNull('source_archived_at')
                ->lockForUpdate()
                ->findOrFail($renewalLead);

            if ((int) $lead->assigned_to === (int) $employee->id) {
                return 'Already assigned to this employee.';
            }

            $error = $recycling->assignmentError($lead, (int) $employee->id);

            if ($error === null) {
                $lead->update([
                    'assigned_to' => $employee->id,
                    'assigned_by' => $request->user()->id,
                    'assigned_at' => now(),
                ]);
            }

            return $error;
        }, 3);

        return $error === null
            ? back()->with('success', 'Renewal lead assigned successfully.')
            : back()->with('error', $error);
    }

    public function bulkAssign(Request $request, RenewalLeadRecycling $recycling)
    {
        abort_unless($this->canAssign($request), 403);

        $validated = $request->validate([
            'lead_ids' => ['required', 'array', 'min:1', 'max:500'],
            'lead_ids.*' => ['required', 'integer', 'distinct'],
            'assigned_to' => ['required', 'integer'],
        ]);

        $employee = $this->assignableEmployees($request)
            ->findOrFail($validated['assigned_to']);

        $count = DB::transaction(function () use ($request, $validated, $employee, $recycling): int {
            $leads = $this->companyLeads($request)
                ->whereNull('source_archived_at')
                ->whereIn('id', $validated['lead_ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $count = 0;

            foreach ($leads as $lead) {
                if ((int) $lead->assigned_to === (int) $employee->id
                    || $recycling->assignmentError($lead, (int) $employee->id) !== null) {
                    continue;
                }

                $lead->update([
                    'assigned_to' => $employee->id,
                    'assigned_by' => $request->user()->id,
                    'assigned_at' => now(),
                ]);

                $count++;
            }

            return $count;
        }, 3);

        $skipped = count($validated['lead_ids']) - $count;

        return back()->with(
            $count > 0 ? 'success' : 'error',
            "{$count} renewal leads assigned. {$skipped} skipped."
        );
    }

    public function history(Request $request, int $renewalLead)
    {
        $lead = $this->companyLeads($request)
            ->whereNull('source_archived_at')
            ->findOrFail($renewalLead);

        $histories = $lead->callHistories()
            ->where('company_id', $lead->company_id)
            ->with('user:id,name')
            ->orderByDesc('call_at')
            ->orderByDesc('id')
            ->paginate(50);

        $histories->through(function (RenewalCallHistory $call) use ($lead) {
            return [
                'id' => $call->id,
                'employee' => $call->user?->name ?? 'Unknown',
                'mobile' => $call->mobile,
                'call_status' => $call->call_status,
                'direction' => $call->direction,
                'call_type' => $call->call_type,
                'duration' => $call->call_duration,
                'remarks' => $call->remarks,
                'date' => ($call->call_at ?? $call->created_at)
                    ?->copy()
                    ->setTimezone('Asia/Kolkata')
                    ->format('d M Y, h:i A'),
                'recording_url' => $call->recording
                    ? route('renewal-leads.recording', [
                        'renewalLead' => $lead->id,
                        'history' => $call->id,
                    ])
                    : null,
            ];
        });

        return response()->json($histories)->header('Cache-Control', 'private, no-store');
    }

    public function recording(Request $request, int $renewalLead, int $history)
    {
        $lead = $this->companyLeads($request)->findOrFail($renewalLead);

        $call = $lead->callHistories()
            ->where('company_id', $lead->company_id)
            ->findOrFail($history);

        $path = (string) $call->recording;
        abort_unless(
            str_starts_with($path, 'renewal_call_recordings/')
            && !str_contains($path, '..')
            && !str_contains($path, '\\'),
            404
        );

        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'mp4' => 'audio/mp4',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
            'webm' => 'audio/webm',
            '3gp' => 'audio/3gpp',
            'amr' => 'audio/amr',
            default => 'application/octet-stream',
        };

        return response()->file($disk->path($path), [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function companyId(Request $request): int
    {
        $user = $request->user();

        $companyId = $user->hasRole('super_admin')
            ? (int) config('postimage_renewals.company_id')
            : (int) $user->company_id;

        abort_if($companyId < 1, 403, 'Renewal leads company is not configured.');

        return $companyId;
    }

    private function assignableEmployees(Request $request): Builder
    {
        return RenewalLeadRecycling::employees($this->companyId($request));
    }

    private function canAssign(Request $request): bool
    {
        return $request->user()->hasAnyRole(['super_admin', 'owner', 'admin']);
    }

    private function companyLeads(Request $request): Builder
    {
        $query = RenewalLead::query()->where('company_id', $this->companyId($request));

        if (!$this->canAssign($request)) {
            $query->where('assigned_to', $request->user()->id);
        }

        return $query;
    }
}