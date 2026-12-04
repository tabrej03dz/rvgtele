@extends('layouts.crm')

@section('title', 'Renewal Lead Packages')

@section('content')
<div class="space-y-4">
    <a href="{{ route('renewal-leads.index') }}"
       class="text-sm font-semibold text-blue-700 hover:underline">
        ← Renewal Leads
    </a>

    <section class="rounded-xl border border-slate-200 bg-white p-4">
        <h1 class="text-xl font-bold text-slate-900">{{ $lead->name ?: 'Customer' }}</h1>

        @if($lead->business_name)
            <p class="text-sm text-slate-600">{{ $lead->business_name }}</p>
        @endif

        <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <dt class="text-slate-500">Phone</dt>
                <dd class="font-medium">{{ $lead->phone ?: '—' }}</dd>
            </div>
            <div>
                <dt class="text-slate-500">Alternate phone</dt>
                <dd class="font-medium">{{ $lead->phone1 ?: '—' }}</dd>
            </div>
            <div>
                <dt class="text-slate-500">Email</dt>
                <dd class="font-medium break-all">{{ $lead->email ?: '—' }}</dd>
            </div>
            <div>
                <dt class="text-slate-500">PostImage customer ID</dt>
                <dd class="font-medium">{{ $lead->postimage_user_id }}</dd>
            </div>
        </dl>
    </section>

    <h2 class="text-base font-bold text-slate-900">Package History</h2>

    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="w-full whitespace-nowrap text-left text-sm">
            <thead class="bg-slate-50 text-slate-600">
                <tr>
                    <th class="px-4 py-3">Package</th>
                    <th class="px-4 py-3">Start date</th>
                    <th class="px-4 py-3">Expiry date</th>
                    <th class="px-4 py-3">Selling price</th>
                    <th class="px-4 py-3">Source status</th>
                    <th class="px-4 py-3">Current validity</th>
                    <th class="px-4 py-3">Invoice</th>
                </tr>
            </thead>

            <tbody class="divide-y divide-slate-100">
            @forelse($packages as $package)
                @php
                    $start = $package->start_date->toDateString();
                    $expiry = $package->expiry_date->toDateString();

                    $validity = match (true) {
                        $package->source_removed_at !== null => 'Removed in PostImage',
                        $expiry < $today => 'Expired',
                        (string) $package->package_status !== '1' => 'Inactive',
                        $start > $today => 'Upcoming',
                        default => 'Active',
                    };

                    $invoice = $package->invoice_url;
                    $canOpenInvoice = $invoice
                        && filter_var($invoice, FILTER_VALIDATE_URL)
                        && in_array(parse_url($invoice, PHP_URL_SCHEME), ['http', 'https'], true);
                @endphp

                <tr>
                    <td class="px-4 py-3">
                        <div class="font-semibold">
                            {{ $package->package_name ?: 'Package #'.$package->postimage_package_id }}
                        </div>
                        <div class="text-xs text-slate-500">
                            PostImage row #{{ $package->postimage_user_package_id }}
                        </div>
                    </td>
                    <td class="px-4 py-3">{{ $package->start_date->format('d M Y') }}</td>
                    <td class="px-4 py-3">{{ $package->expiry_date->format('d M Y') }}</td>
                    <td class="px-4 py-3">{{ $package->selling_price ?? '—' }}</td>
                    <td class="px-4 py-3">
                        {{ match ((string) $package->package_status) {
                            '1' => 'Active (1)',
                            '0' => 'Inactive (0)',
                            default => 'Unknown',
                        } }}
                    </td>
                    <td class="px-4 py-3 font-medium">{{ $validity }}</td>
                    <td class="px-4 py-3">
                        @if($canOpenInvoice)
                            <a href="{{ $invoice }}" target="_blank" rel="noopener noreferrer"
                               class="font-semibold text-blue-700 hover:underline">
                                Open invoice
                            </a>
                        @else
                            —
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="px-4 py-10 text-center text-slate-500">
                        No packages synced for this customer.
                    </td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>

    {{ $packages->links() }}
</div>
@endsection