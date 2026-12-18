@extends('layouts.crm')

@section('title', 'Sale Leads')

@section('content')
    <div class="space-y-4">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-xl font-bold text-slate-900">Sale Leads</h1>
            <a href="{{ route('calling-crm.index', $fromCallHistory ? $historyFilters : []) }}"
                class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                Back to Call History
            </a>
        </header>

        @if (session('calling_crm_sale_success'))
            <p role="status" class="rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800">
                {{ session('calling_crm_sale_success') }}
            </p>
        @endif

        @if ($errors->any())
            <ul role="alert" class="space-y-1 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        <form method="GET" action="{{ route('calling-crm.sales') }}"
            class="flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white p-4">
            <input type="hidden" name="per_page" value="{{ $leads->perPage() }}">

            @if ($fromCallHistory)
                <input type="hidden" name="from_call_history" value="1">
            @endif

            @foreach (['hot_only', 'lead_id', 'status', 'date_range', 'date_from', 'date_to', 'status_source', 'call_source', 'direction', 'call_type'] as $key)
                @if (isset($historyFilters[$key]))
                    <input type="hidden" name="{{ $key }}" value="{{ $historyFilters[$key] }}">
                @endif
            @endforeach

            <label class="min-w-48 flex-1 text-sm font-medium text-slate-700">
                Search
                <input type="search" name="search" maxlength="255" value="{{ $search }}"
                    placeholder="{{ $fromCallHistory ? 'Name, mobile, employee, lead ID' : 'Name, company or mobile' }}"
                    class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>

            <label class="min-w-40 text-sm font-medium text-slate-700">
                Category
                <select name="category" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="">All categories</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" @selected($categoryId === (int) $category->id)>
                            {{ $category->name }}
                        </option>
                    @endforeach
                </select>
            </label>

            @if ($canFilterEmployees)
                <label class="min-w-40 text-sm font-medium text-slate-700">
                    Employee
                    <select name="user_id" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
                        <option value="">All employees</option>
                        @foreach ($users as $employee)
                            <option value="{{ $employee->id }}" @selected($selectedUserId === (int) $employee->id)>
                                {{ $employee->name }}
                            </option>
                        @endforeach
                    </select>
                </label>
            @endif

            <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800">
                Apply Filters
            </button>
            <a href="{{ route('calling-crm.sales') }}" class="px-2 py-2 text-sm font-semibold text-slate-600 hover:text-slate-900">
                Reset
            </a>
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
            $saleDateRange = $historyFilters['date_range'] ?? 'all';
            $saleRangeLabel = $saleDateRange === 'custom'
                ? ($historyFilters['date_from'] ?? '') . ' to ' . ($historyFilters['date_to'] ?? '')
                : $dateRangeLabels[$saleDateRange];
        @endphp

        @if ($fromCallHistory || $saleDateRange !== 'all')
            <p class="rounded-lg border border-slate-200 bg-white p-3 text-sm text-slate-700">
                <strong>Call date:</strong> {{ $saleRangeLabel }}
                @foreach (['status' => 'Call status', 'call_source' => 'Call source', 'direction' => 'Direction', 'call_type' => 'Call type'] as $key => $label)
                    @if (!empty($historyFilters[$key]) && $historyFilters[$key] !== 'all')
                        · <strong>{{ $label }}:</strong> {{ ucwords(str_replace('_', ' ', $historyFilters[$key])) }}
                    @endif
                @endforeach
                @if (!empty($historyFilters['hot_only']))
                    · Interested leads only
                @endif
                @if (!empty($historyFilters['lead_id']))
                    · Lead ID {{ $historyFilters['lead_id'] }}
                @endif
                @if ($saleDateRange !== 'all')
                    <span class="block mt-1">Currently sold leads with matching calls in this date range (not the sale marking date).</span>
                @endif
            </p>
        @endif

        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white" aria-label="Sale leads">
            <p class="border-b border-slate-200 px-4 py-3 text-sm font-semibold text-slate-700">
                {{ number_format($leads->total()) }} {{ $leads->total() === 1 ? 'sale lead' : 'sale leads' }}
            </p>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[700px] text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr>
                            <th scope="col" class="px-4 py-3">Lead</th>
                            <th scope="col" class="px-4 py-3">Mobile</th>
                            <th scope="col" class="px-4 py-3">City / State</th>
                            <th scope="col" class="px-4 py-3">Category</th>
                            <th scope="col" class="px-4 py-3">Assigned To</th>
                            @if ($canUndoSale)
                                <th scope="col" class="px-4 py-3">Action</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 text-slate-800">
                        @forelse ($leads as $lead)
                            <tr>
                                <td class="px-4 py-3">
                                    <p class="font-semibold">{{ $lead->name ?: 'Unnamed Lead' }}</p>
                                    @if ($lead->company_name)
                                        <p class="text-xs text-slate-600">{{ $lead->company_name }}</p>
                                    @endif
                                    <p class="text-xs text-slate-500">Lead ID {{ $lead->id }}</p>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3">{{ $lead->mobile ?: '—' }}</td>
                                <td class="px-4 py-3">
                                    {{ implode(', ', array_filter([$lead->city, $lead->state])) ?: '—' }}
                                </td>
                                <td class="px-4 py-3">{{ $lead->leadCategory?->name ?? '—' }}</td>
                                <td class="px-4 py-3">{{ $lead->assignedUser?->name ?? 'Unassigned' }}</td>
                                @if ($canUndoSale)
                                    <td class="px-4 py-3">
                                        @if ((int) $lead->company_id === (int) auth()->user()->company_id)
                                            <form method="POST" action="{{ route('calling-crm.leads.sale.undo', ['lead' => $lead->id]) }}"
                                                onsubmit="return confirm('Undo sale for this lead?')">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit"
                                                    class="whitespace-nowrap rounded-lg border border-slate-300 px-3 py-2 font-semibold text-slate-700 hover:bg-slate-50">
                                                    Undo Sale
                                                </button>
                                            </form>
                                        @else
                                            —
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $canUndoSale ? 6 : 5 }}" class="px-4 py-10 text-center text-slate-600">
                                    No sale leads found.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($leads->hasPages())
                <div class="border-t border-slate-200 p-4">
                    {{ $leads->links() }}
                </div>
            @endif
        </section>
    </div>
@endsection
