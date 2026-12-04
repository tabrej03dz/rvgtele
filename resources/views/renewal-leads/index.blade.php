@extends('layouts.crm')

@section('title', 'Renewal Leads')

@section('content')
<div class="space-y-4">
    <h1 class="text-xl font-bold text-slate-900">Renewal Leads</h1>

    <form method="GET" action="{{ route('renewal-leads.index') }}"
          class="flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white p-4">
        <label class="flex min-w-52 flex-1 flex-col gap-1 text-sm font-medium text-slate-700">
            Search customer
            <input type="search" name="q" value="{{ $search }}" maxlength="100"
                   placeholder="Name, business or phone"
                   class="rounded-lg border border-slate-300 px-3 py-2">
        </label>

        <label class="flex flex-col gap-1 text-sm font-medium text-slate-700">
            Package expiry
            <select name="package" class="rounded-lg border border-slate-300 px-3 py-2">
                <option value="">All customers</option>
                <option value="expiring_soon" @selected($packageFilter === 'expiring_soon')>
                    Expires in the next 30 days
                </option>
            </select>
        </label>

        <button class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">
            Filter
        </button>

        @if($search !== '' || $packageFilter !== '')
            <a href="{{ route('renewal-leads.index') }}"
               class="px-2 py-2 text-sm font-medium text-slate-600">Clear</a>
        @endif
    </form>

    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="w-full whitespace-nowrap text-left text-sm">
            <thead class="bg-slate-50 text-slate-600">
                <tr>
                    <th class="px-4 py-3">Customer</th>
                    <th class="px-4 py-3">Phone</th>
                    <th class="px-4 py-3">City</th>
                    <th class="px-4 py-3">Customer status</th>
                    <th class="px-4 py-3">Packages</th>
                    <th class="px-4 py-3">Action</th>
                </tr>
            </thead>

            <tbody class="divide-y divide-slate-100">
            @forelse($leads as $lead)
                <tr>
                    <td class="px-4 py-3">
                        <div class="font-semibold text-slate-900">{{ $lead->name ?: '—' }}</div>
                        @if($lead->business_name)
                            <div class="text-xs text-slate-500">{{ $lead->business_name }}</div>
                        @endif
                    </td>
                    <td class="px-4 py-3">{{ $lead->phone ?: '—' }}</td>
                    <td class="px-4 py-3">{{ $lead->city ?: '—' }}</td>
                    <td class="px-4 py-3">
                        {{ match ((string) $lead->customer_status) {
                            '1' => 'Active',
                            '0', 'inactive' => 'Inactive',
                            'new' => 'New',
                            default => '—',
                        } }}
                    </td>
                    <td class="px-4 py-3">{{ $lead->packages_count }}</td>
                    <td class="px-4 py-3">
                        <a href="{{ route('renewal-leads.show', $lead->id) }}"
                           class="font-semibold text-blue-700 hover:underline">
                            View Packages
                        </a>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="px-4 py-10 text-center text-slate-500">
                        No renewal leads found.
                    </td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>

    {{ $leads->links() }}
</div>
@endsection