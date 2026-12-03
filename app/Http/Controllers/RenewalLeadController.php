<?php

namespace App\Http\Controllers;

use App\Models\RenewalLead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RenewalLeadController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'package' => ['nullable', 'in:expiring_soon'],
        ]);

        $search = trim($filters['q'] ?? '');
        $packageFilter = $filters['package'] ?? '';
        $today = today();

        $query = $this->companyLeads($request)
            ->whereNull('source_archived_at')
            ->withCount([
                'packages' => fn (Builder $packages) => $packages->whereNull('source_removed_at'),
            ]);

        if ($search !== '') {
            $match = '%'.$search.'%';

            $query->where(function (Builder $leads) use ($match): void {
                $leads->whereLike('name', $match)
                    ->orWhereLike('business_name', $match)
                    ->orWhereLike('phone', $match)
                    ->orWhereLike('phone1', $match)
                    ->orWhereLike('change_number', $match);
            });
        }

        if ($packageFilter === 'expiring_soon') {
            $query->whereHas('packages', function (Builder $packages) use ($today): void {
                $packages->whereNull('source_removed_at')
                    ->where('package_status', '1')
                    ->where('start_date', '<=', $today->toDateString())
                    ->whereBetween('expiry_date', [
                        $today->toDateString(),
                        $today->copy()->addDays(30)->toDateString(),
                    ]);
            });
        }

        $leads = $query->orderBy('name')
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString();

        return view('renewal-leads.index', compact('leads', 'search', 'packageFilter'));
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

    private function companyLeads(Request $request): Builder
    {
        $user = $request->user();

        $companyId = $user->hasRole('super_admin')
            ? (int) config('postimage_renewals.company_id')
            : (int) $user->company_id;

        abort_if($companyId < 1, 403, 'Renewal leads company is not configured.');

        return RenewalLead::query()->where('company_id', $companyId);
    }
}