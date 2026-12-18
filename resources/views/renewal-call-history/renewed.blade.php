@extends('layouts.crm')

@section('title', 'Renewed Leads')

@section('content')
    <div class="space-y-4">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-xl font-bold text-slate-900">Renewed Leads</h1>
            <a href="{{ route('renewal-call-history.index', $fromCallHistory ? $historyFilters : []) }}"
                class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                Back to Renewal Call History
            </a>
        </header>

        @if (session('renewal_mark_success'))
            <p role="status" class="rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800">
                {{ session('renewal_mark_success') }}
            </p>
        @endif

        @if ($errors->any())
            <ul role="alert" class="space-y-1 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        <form method="GET" action="{{ route('renewal-call-history.renewed') }}"
            class="grid items-end gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-2 xl:grid-cols-3">
            <input type="hidden" name="per_page" value="{{ $leads->perPage() }}">

            @if ($fromCallHistory)
                <input type="hidden" name="from_call_history" value="1">
            @endif

            @foreach (['hot_only', 'status', 'date_range', 'date_from', 'date_to', 'direction', 'call_type', 'no_leads'] as $key)
                @if (isset($historyFilters[$key]))
                    <input type="hidden" name="{{ $key }}" value="{{ $historyFilters[$key] }}">
                @endif
            @endforeach

            @if ($renewalLeadId !== null)
                <input type="hidden" name="renewal_lead_id" value="{{ $renewalLeadId }}">
            @endif

            <label class="min-w-0 text-sm font-medium text-slate-700">
                Search Customer
                <input type="search" name="search" maxlength="255" value="{{ $search }}"
                    placeholder="{{ $fromCallHistory ? 'Name, mobile, employee or lead ID' : 'Name, business, mobile or lead ID' }}"
                    class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>

            @if ($canFilterEmployees)
                <label class="min-w-0 text-sm font-medium text-slate-700">
                    Employee
                    <select name="user_id" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2">
                        <option value="">All employees</option>
                        @foreach ($users as $employee)
                            <option value="{{ $employee->id }}" @selected($selectedUserId === (int) $employee->id)>
                                {{ $employee->name }}
                            </option>
                        @endforeach
                    </select>
                </label>
            @endif

            <label class="min-w-0 text-sm font-medium text-slate-700">
                Customer Status
                <select name="customer_status" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2">
                    <option value="">All customers</option>
                    <option value="active" @selected($customerStatus === 'active')>Active</option>
                    <option value="inactive" @selected($customerStatus === 'inactive')>Inactive</option>
                </select>
            </label>

            <label class="min-w-0 text-sm font-medium text-slate-700">
                Package Expiry
                <select name="package" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2">
                    <option value="">All packages</option>
                    <option value="expiring_soon" @selected($packageFilter === 'expiring_soon')>Expiring in 30 days</option>
                    <option value="expired_two_months" @selected($packageFilter === 'expired_two_months')>Expired before 2 months</option>
                </select>
            </label>

            <div class="flex flex-wrap items-center gap-2">
                <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800">
                    Apply Filters
                </button>
                <a href="{{ route('renewal-call-history.renewed') }}" class="px-2 py-2 text-sm font-semibold text-slate-600 hover:text-slate-900">
                    Reset
                </a>
            </div>
        </form>

        @php
            $dateRangeLabels = [
                'all' => 'All Time',
                'today' => 'Today',
                'yesterday' => 'Yesterday',
                'last_7_days' => 'Last 7 Days',
                'last_30_days' => 'Last 30 Days',
                'custom' => 'Custom Date Range',
            ];
            $renewedDateRange = $historyFilters['date_range'] ?? 'all';
            $renewedRangeLabel = $renewedDateRange === 'custom'
                ? ($historyFilters['date_from'] ?? '') . ' to ' . ($historyFilters['date_to'] ?? '')
                : $dateRangeLabels[$renewedDateRange];
        @endphp

        @if ($fromCallHistory || $renewedDateRange !== 'all')
            <p class="rounded-lg border border-slate-200 bg-white p-3 text-sm text-slate-700">
                <strong>Call date:</strong> {{ $renewedRangeLabel }}
                @foreach (['status' => 'Call status', 'direction' => 'Direction', 'call_type' => 'Call type'] as $key => $label)
                    @if (!empty($historyFilters[$key]))
                        · <strong>{{ $label }}:</strong> {{ ucwords(str_replace('_', ' ', $historyFilters[$key])) }}
                    @endif
                @endforeach
                @if (!empty($historyFilters['hot_only']))
                    · Hot leads only
                @endif
                @if (!empty($historyFilters['renewal_lead_id']))
                    · Lead ID {{ $historyFilters['renewal_lead_id'] }}
                @endif
                @if (!empty($historyFilters['no_leads']))
                    · No linked leads
                @endif
                @if ($renewedDateRange !== 'all')
                    <span class="block mt-1">Currently marked renewed leads with matching calls in the selected date range (not the renewal marking date).</span>
                @endif
            </p>
        @endif

        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white" aria-label="Renewed leads">
            <p class="border-b border-slate-200 px-4 py-3 text-sm font-semibold text-slate-700">
                {{ number_format($leads->total()) }} {{ $leads->total() === 1 ? 'renewed lead' : 'renewed leads' }}
            </p>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[700px] text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr>
                            <th scope="col" class="px-4 py-3">Customer</th>
                            <th scope="col" class="px-4 py-3">Mobile</th>
                            <th scope="col" class="px-4 py-3">City / State</th>
                            <th scope="col" class="px-4 py-3">Customer Status</th>
                            <th scope="col" class="px-4 py-3">Assigned To</th>
                            @if ($canUndoRenewed)
                                <th scope="col" class="px-4 py-3">Action</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 text-slate-800">
                        @forelse ($leads as $lead)
                            @php
                                $customerLabel = match ((string) $lead->customer_status) {
                                    '1', 'active' => 'Active',
                                    '0', 'inactive' => 'Inactive',
                                    'new' => 'New',
                                    default => 'Unknown',
                                };
                            @endphp
                            <tr>
                                <td class="px-4 py-3">
                                    <p class="font-semibold">{{ $lead->business_name ?: ($lead->name ?: 'Unnamed Customer') }}</p>
                                    @if ($lead->name && $lead->business_name && $lead->name !== $lead->business_name)
                                        <p class="text-xs text-slate-600">{{ $lead->name }}</p>
                                    @endif
                                    <p class="text-xs text-slate-500">Lead ID {{ $lead->id }}</p>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3">{{ $lead->phone ?: ($lead->phone1 ?: ($lead->change_number ?: '—')) }}</td>
                                <td class="px-4 py-3">{{ implode(', ', array_filter([$lead->city, $lead->state])) ?: '—' }}</td>
                                <td class="px-4 py-3">{{ $customerLabel }}</td>
                                <td class="px-4 py-3">{{ $lead->assignedUser?->name ?? 'Unassigned' }}</td>
                                @if ($canUndoRenewed)
                                    <td class="px-4 py-3">
                                        <form method="POST" action="{{ route('renewal-call-history.renew.undo', ['renewalLead' => $lead->id]) }}"
                                            onsubmit="return confirm('Undo renewal for this lead?')">
                                            @csrf
                                            @method('PATCH')
                                            <button type="submit"
                                                class="whitespace-nowrap rounded-lg border border-slate-300 px-3 py-2 font-semibold text-slate-700 hover:bg-slate-50">
                                                Undo Renew
                                            </button>
                                        </form>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $c0anUndoRenewed ? 6 : 5 }}" class="px-4 py-10 text-center text-slate-600">
                                    No renewed leads found.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($leads->hasPages())
                <div class="border-t border-slate-200 p-4">{{ $leads->links() }}</div>
            @endif
        </section>
    </div>
@endsection
