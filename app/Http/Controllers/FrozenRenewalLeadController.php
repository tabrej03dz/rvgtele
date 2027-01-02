<?php

namespace App\Http\Controllers;

use App\Models\RenewalLead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class FrozenRenewalLeadController extends Controller
{
    private const DEFAULT_PER_PAGE = 25;

    private const MAX_PER_PAGE = 500;

    public function index(Request $request): View|RedirectResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_PER_PAGE],
            'page' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ]);

        $search = trim($validated['q'] ?? '');
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);
        $maxPerPage = self::MAX_PER_PAGE;
        $query = $this->frozenLeads($request);

        if ($search !== '') {
            $match = '%' . $search . '%';

            $query->where(function (Builder $leads) use ($match): void {
                $leads->whereLike('name', $match)
                    ->orWhereLike('business_name', $match)
                    ->orWhereLike('phone', $match)
                    ->orWhereLike('phone1', $match)
                    ->orWhereLike('change_number', $match);
            });
        }

        $leads = $query->orderByDesc('frozen_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        // After unfreezing the last remaining rows on a page, return to
        // the last available page without losing the search or page size.
        if ($leads->currentPage() > $leads->lastPage()) {
            return redirect()->route('frozen-renewal-leads.index', [
                'q' => $search,
                'per_page' => $perPage,
                'page' => $leads->lastPage(),
            ]);
        }

        return view('renewal-leads.frozen', compact('leads', 'search', 'perPage', 'maxPerPage'));
    }

    public function unfreeze(Request $request): RedirectResponse
    {
        $query = $this->frozenLeads($request);

        $validated = $request->validate([
            'lead_ids' => ['required', 'array', 'min:1', 'max:' . self::MAX_PER_PAGE],
            'lead_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $count = DB::transaction(function () use ($query, $validated): int {
            $ids = (clone $query)
                ->whereKey($validated['lead_ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');

            if ($ids->isEmpty()) {
                return 0;
            }

            DB::table('renewal_lead_refusals')
                ->whereIn('renewal_lead_id', $ids)
                ->delete();

            return (clone $query)->whereKey($ids->all())->update([
                'frozen_at' => null,
                'call_status' => 'pending',
                'assigned_to' => null,
                'assigned_by' => null,
                'assigned_at' => null,
                'release_at' => null,
                'demo_activity_at' => null,
            ]);
        }, 3);

        if ($count === 0) {
            return back()->with(
                'error',
                'No selected frozen renewal leads were available to unfreeze.'
            );
        }

        $skipped = count($validated['lead_ids']) - $count;
        $message = "{$count} renewal lead(s) unfrozen. Status is Pending.";

        if ($skipped > 0) {
            $message .= " {$skipped} selection(s) skipped.";
        }

        return back()->with('success', $message);
    }

    /**
     * Archive selected frozen leads without deleting call history or recordings.
     */
    public function deleteSelected(Request $request): RedirectResponse
    {
        $query = $this->frozenLeads($request);
        $validated = $request->validate([
            'lead_ids' => ['required', 'array', 'min:1', 'max:' . self::MAX_PER_PAGE],
            'lead_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $count = DB::transaction(function () use ($query, $validated): int {
            $leads = (clone $query)
                ->whereNull('local_deleted_at')
                ->where('is_renewed', false)
                ->whereKey($validated['lead_ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $now = now();

            foreach ($leads as $lead) {
                // Match regular renewal deletion; keep the freeze marker and history.
                // The local marker prevents upstream sync from restoring the lead.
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

            if ($leads->isNotEmpty()) {
                DB::table('renewal_call_reminders')
                    ->where('company_id', (int) config('postimage_renewals.company_id'))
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
            return back()->with('error', 'No eligible frozen renewal leads were found to delete.');
        }

        $skipped = count($validated['lead_ids']) - $count;
        $message = "{$count} frozen renewal lead(s) deleted. Call history retained.";

        if ($skipped > 0) {
            $message .= " {$skipped} ineligible selection(s) skipped.";
        }

        return back()->with('success', $message);
    }

    private function frozenLeads(Request $request): Builder
    {
        $user = $request->user();

        abort_unless($user->is_active && $user->hasRole('super_admin'), 403);

        $companyId = (int) config('postimage_renewals.company_id');

        abort_if($companyId < 1, 403, 'Renewal leads company is not configured.');

        return RenewalLead::query()
            ->where('company_id', $companyId)
            ->whereNull('source_archived_at')
            ->whereNotNull('frozen_at');
    }
}
