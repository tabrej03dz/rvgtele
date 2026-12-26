<?php

namespace App\Http\Controllers;

use App\Models\RenewalCallHistory;
use App\Models\RenewalLead;
use App\Models\User;
use App\Services\RenewalLeadRecycling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class RenewalLeadController extends Controller
{
    // Match legacy spellings to the canonical status used by the calling API.
    private const STATUS_KEY_SQL = "CASE LOWER(REPLACE(REPLACE(TRIM(renewal_leads.call_status), ' ', '_'), '-', '_'))
        WHEN 'not_answer' THEN 'no_answer'
        WHEN 'not_answered' THEN 'no_answer'
        WHEN 'not_anwered' THEN 'no_answer'
        WHEN 'no_answered' THEN 'no_answer'
        WHEN 'unanswered' THEN 'no_answer'
        WHEN 'demo_send' THEN 'demo_sent'
        WHEN 'intrested' THEN 'interested'
        WHEN '' THEN 'pending'
        ELSE COALESCE(LOWER(REPLACE(REPLACE(TRIM(renewal_leads.call_status), ' ', '_'), '-', '_')), 'pending')
        END";

    private const DEFAULT_PER_PAGE = 25;

    private const MAX_PER_PAGE = 500;

    public function index(Request $request): View|RedirectResponse
    {
        $this->authorizeRenewalAccess($request);
        $canAssign = $this->canAssign($request);

        $rules = [
            'q' => ['nullable', 'string', 'max:100'],
            'package' => ['nullable', 'in:expiring_soon'],
            'customer_status' => ['nullable', 'in:active,inactive'],
            'call_status' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_PER_PAGE],
            'page' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ];

        // Only managers may select a different employee or the unassigned pool.
        // For employees, ignore these query parameters altogether.
        if ($canAssign) {
            $rules['assignment'] = ['nullable', 'in:assigned,unassigned'];
            $rules['employee_id'] = ['nullable', 'integer', 'min:1'];
        }

        $filters = $request->validate($rules);
        $filterQuery = $filters;
        unset($filterQuery['page']);

        $search = trim($filters['q'] ?? '');
        $packageFilter = $filters['package'] ?? '';
        $customerStatusFilter = $filters['customer_status'] ?? '';
        $callStatusFilter = $filters['call_status'] ?? '';
        $today = today();
        $canDelete = $this->canDelete($request);
        $perPage = (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE);
        $maxPerPage = self::MAX_PER_PAGE;

        $query = $this->companyLeads($request)
            ->openForCalling()
            ->whereNull('source_archived_at');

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

        if ($canAssign) {
            if (($filters['assignment'] ?? '') === 'assigned') {
                $query->whereNotNull('renewal_leads.assigned_to');
            }

            if (($filters['assignment'] ?? '') === 'unassigned') {
                $query->whereNull('renewal_leads.assigned_to');
            }

            if (!empty($filters['employee_id'])) {
                $query->where('renewal_leads.assigned_to', $filters['employee_id']);
            }
        }

        // Count all matching leads before applying the selected call-status tab.
        // Other filters (search, package, customer, assignment and employee) remain active.
        $callStatusCounts = (clone $query)
            ->selectRaw(self::STATUS_KEY_SQL . ' AS status_key, COUNT(*) AS total')
            ->groupByRaw(self::STATUS_KEY_SQL)
            ->pluck('total', 'status_key');

        $callStatusTabs = [
            '' => 'All',
            'pending' => 'Pending',
            'no_answer' => 'Not Answered',
            'demo_sent' => 'Demo Sent',
            'not_interested' => 'Not Interested',
            'interested' => 'Interested',
            'converted' => 'Converted',
        ];

        // Keep uncommon/legacy statuses visible rather than silently hiding them.
        foreach ($callStatusCounts->keys()->sort() as $status) {
            $status = (string) $status;
            if (!array_key_exists($status, $callStatusTabs)) {
                $callStatusTabs[$status] = ucwords(str_replace('_', ' ', $status));
            }
        }

        if ($callStatusFilter !== '' && !array_key_exists($callStatusFilter, $callStatusTabs)) {
            $callStatusTabs[$callStatusFilter] = ucwords(str_replace('_', ' ', $callStatusFilter));
        }

        $allCallStatusCount = (int) $callStatusCounts->sum();

        if ($callStatusFilter !== '') {
            $query->whereRaw('(' . self::STATUS_KEY_SQL . ') = ?', [$callStatusFilter]);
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

        $leads = $query
            ->select('renewal_leads.*')
            ->selectRaw(self::STATUS_KEY_SQL . ' AS status_key')
            ->with('assignedUser:id,name')
            ->withCount([
                'packages' => fn (Builder $packages) =>
                    $packages->whereNull('source_removed_at'),
                'callHistories',
            ])
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage)
            ->appends($filterQuery);

        // Deletion/reset can empty the final page. Stay on a valid page and
        // retain the active filters and the previous action's flash message.
        if ($leads->currentPage() > $leads->lastPage()) {
            $request->session()->reflash();

            return redirect()->route('renewal-leads.index', array_merge(
                $filterQuery,
                ['page' => $leads->lastPage()]
            ));
        }

        return view('renewal-leads.index', compact(
            'leads',
            'search',
            'packageFilter',
            'customerStatusFilter',
            'callStatusFilter',
            'callStatusTabs',
            'callStatusCounts',
            'allCallStatusCount',
            'employees',
            'assignableEmployees',
            'canAssign',
            'canDelete',
            'perPage',
            'maxPerPage',
            'filterQuery'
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

    /**
     * Reset selected leads to Pending, optionally returning them to the pool.
     * Never delete recordings, call histories, or refusal records.
     */
    public function resetPending(Request $request): RedirectResponse
    {
        abort_unless($this->canAssign($request) && $request->user()->is_active, 403);

        $validated = $request->validate([
            'lead_ids' => ['required', 'array', 'min:1', 'max:500'],
            'lead_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'reset_action' => ['required', 'in:pending,unassign_pending'],
        ]);

        $unassign = $validated['reset_action'] === 'unassign_pending';

        $count = DB::transaction(function () use ($request, $validated, $unassign): int {
            $leads = $this->companyLeads($request)
                ->openForCalling()
                ->whereNull('source_archived_at')
                ->where('is_renewed', false)
                ->whereKey($validated['lead_ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($leads as $lead) {
                // Clear call-status retention; otherwise recycling can undo the reset.
                $values = [
                    'call_status' => 'pending',
                    'release_at' => null,
                    'demo_activity_at' => null,
                ];

                if ($unassign) {
                    $values += [
                        'assigned_to' => null,
                        'assigned_by' => null,
                        'assigned_at' => null,
                    ];
                }

                $lead->forceFill($values)->save();
            }

            return $leads->count();
        }, 3);

        if ($count === 0) {
            return back()->with('error', 'No eligible renewal leads were found to reset.');
        }

        $skipped = count($validated['lead_ids']) - $count;
        $message = $unassign
            ? "{$count} renewal lead(s) unassigned and set to Pending."
            : "{$count} renewal lead(s) set to Pending; assignment retained.";

        if ($skipped > 0) {
            $message .= " {$skipped} ineligible selection(s) skipped.";
        }

        return back()->with('success', $message);
    }

    /**
     * Locally delete a lead by archiving it, retaining all related records.
     * Postimage sync respects local_deleted_at and cannot reactivate it.
     */
    public function deleteSelected(Request $request): RedirectResponse
    {
        abort_unless($this->canDelete($request), 403);

        $validated = $request->validate([
            'lead_ids' => ['required', 'array', 'min:1', 'max:' . self::MAX_PER_PAGE],
            'lead_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $count = DB::transaction(function () use ($request, $validated): int {
            $leads = $this->companyLeads($request)
                ->openForCalling()
                ->whereNull('source_archived_at')
                ->whereNull('local_deleted_at')
                ->where('is_renewed', false)
                ->whereKey($validated['lead_ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Reuse the same per-lead rules as the web buttons.
            $leads = $leads->filter(
                fn (RenewalLead $lead) => $lead->canBeDeletedBy($request->user())
            );

            $now = now();

            foreach ($leads as $lead) {
                // Use the existing archive flag so every existing calling,
                // dashboard, assignment, reminder and recycling query excludes it.
                $lead->forceFill([
                    'local_deleted_at' => $now,
                    'source_archived_at' => $now,
                    'assigned_to' => null,
                    'assigned_by' => null,
                    'assigned_at' => null,
                    'release_at' => null,
                    'demo_activity_at' => null,
                ])->save();
            }

            // Stop outstanding reminders without deleting their remarks/history.
            if ($leads->isNotEmpty()) {
                DB::table('renewal_call_reminders')
                    ->where('company_id', $this->companyId($request))
                    ->whereIn('renewal_lead_id', $leads->modelKeys())
                    ->whereNull('dismissed_at')
                    ->whereNull('published_at')
                    ->update([
                        'dismissed_at' => now('UTC')->toDateTimeString(),
                        'updated_at' => $now,
                    ]);
            }

            return $leads->count();
        }, 3);

        if ($count === 0) {
            return back()->with('error', 'No eligible renewal leads were found to delete.');
        }

        $skipped = count($validated['lead_ids']) - $count;
        $message = "{$count} renewal lead(s) deleted from the active list. Call history retained.";

        if ($skipped > 0) {
            $message .= " {$skipped} ineligible selection(s) skipped.";
        }

        return back()->with('success', $message);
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

    private function authorizeRenewalAccess(Request $request): void
    {
        $user = $request->user();

        abort_unless($user && $user->is_active, 403, 'Your account is inactive.');
    }

    private function canViewAllRenewalLeads(Request $request): bool
    {
        $user = $request->user();

        return $user
            && (bool) $user->is_active
            && $user->hasAnyRole(['super_admin', 'owner', 'admin']);
    }

    private function canAssign(Request $request): bool
    {
        return $this->canViewAllRenewalLeads($request);
    }

    private function canDelete(Request $request): bool
    {
        $user = $request->user();

        return $user && RenewalLead::canRequestDeletion($user);
    }

    /**
     * Shared authorization scope for the list, tab counts, details, histories,
     * recordings and all lead mutations. Never derive employee access from
     * a submitted employee_id or from the lead ID in a URL.
     */
    private function companyLeads(Request $request): Builder
    {
        $this->authorizeRenewalAccess($request);

        $user = $request->user();
        $query = RenewalLead::query()
            ->where('renewal_leads.company_id', $this->companyId($request));

        if (!$this->canViewAllRenewalLeads($request)) {
            $query->where('renewal_leads.assigned_to', (int) $user->id);
        }

        return $query;
    }
}