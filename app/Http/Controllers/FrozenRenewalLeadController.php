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
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $search = trim($validated['q'] ?? '');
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
            ->paginate(25)
            ->withQueryString();

        return view('renewal-leads.frozen', compact('leads', 'search'));
    }

    public function unfreeze(Request $request): RedirectResponse
    {
        $query = $this->frozenLeads($request);

        $validated = $request->validate([
            'lead_ids' => ['required', 'array', 'min:1', 'max:100'],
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