@extends('layouts.crm')

@section('title', 'Renewal Call History')

@section('content')

@php

    $statusLabels = [
        'pending' => 'Pending',
        'answered' => 'Answered',
        'completed' => 'Completed',
        'interested' => 'Interested',
        'intrested' => 'Interested',
        'demo_sent' => 'Demo Sent',
        'not_interested' => 'Not Interested',
        'not_answered' => 'Not Answered',
        'not_answer' => 'Not Answered',
        'no_answer' => 'Not Answered',
        'busy' => 'Busy',
        'missed' => 'Missed Call',
        'rejected' => 'Rejected',
        'converted' => 'Converted',
        'follow_up' => 'Follow Up',
    ];

    $statusColors = [
        'pending' => 'gray',
        'answered' => 'green',
        'completed' => 'green',
        'interested' => 'green',
        'intrested' => 'green',
        'demo_sent' => 'green',
        'converted' => 'green',
        'not_interested' => 'red',
        'rejected' => 'red',
        'missed' => 'red',
        'not_answered' => 'amber',
        'not_answer' => 'amber',
        'no_answer' => 'amber',
        'busy' => 'amber',
        'follow_up' => 'blue',
    ];

    $statusLabel = fn ($value) =>
        $statusLabels[$value]
        ?? ($value
            ? ucwords(str_replace('_', ' ', $value))
            : '—');

    $overviewCards = [
        [
            'key' => 'demo_sent',
            'label' => 'Demo Sent',
            'color' => 'green',
            'icon' => 'send',
        ],
        [
            'key' => 'total',
            'label' => 'Total Calling',
            'color' => 'blue',
            'icon' => 'phone',
        ],
        [
            'key' => 'interested',
            'label' => 'Interested',
            'color' => 'green',
            'icon' => 'thumbs-up',
        ],
        [
            'key' => 'not_answered',
            'label' => 'Not Answered',
            'color' => 'amber',
            'icon' => 'phone-missed',
        ],
        [
            'key' => 'not_interested',
            'label' => 'Not Interested',
            'color' => 'red',
            'icon' => 'ban',
        ],
        [
            'key' => 'missed',
            'label' => 'Missed Calls',
            'color' => 'red',
            'icon' => 'phone-missed',
        ],
    ];

    $overviewSections = [
        [
            'title' => "Today's Calling Overview",
            'range' => 'today',
            'counts' => $todayOverview,
        ],
        [
            'title' => 'Overall Calling Overview',
            'range' => 'all',
            'counts' => $overallOverview,
        ],
    ];

    $dateRanges = [
        'all' => 'All Time',
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'last_7_days' => 'Last 7 Days',
        'last_30_days' => 'Last 30 Days',
        'custom' => 'Custom Date Range',
    ];

    $formatDuration = function ($value) {

        if ($value === null) {
            return '—';
        }

        $seconds = max(0, (int) $value);

        return sprintf(
            '%02d:%02d:%02d',
            intdiv($seconds, 3600),
            intdiv($seconds % 3600, 60),
            $seconds % 60
        );
    };

@endphp

<style>

    .rch-page {
        display: grid;
        gap: 10px;
        font-size: 13px;
        color: #1e293b;
    }

    .rch-panel {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        overflow: hidden;
    }

    .rch-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        flex-wrap: wrap;
    }

    .rch-title {
        font-size: 21px;
        font-weight: 750;
        margin: 0;
    }

    .rch-muted {
        color: #64748b;
        font-size: 11px;
    }

    .rch-panel-title {
        padding: 9px 12px;
        border-bottom: 1px solid #e2e8f0;
        font-weight: 700;
        font-size: 14px;
    }

    .rch-cards {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        gap: 8px;
        padding: 8px;
    }

    .rch-card {
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        padding: 9px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 6px;
        text-decoration: none;
        color: inherit;
    }

    .rch-card:hover {
        border-color: #6366f1;
        background: #f8fafc;
    }

    .rch-count {
        display: block;
        font-size: 22px;
        font-weight: 750;
    }

    .rch-badge {
        display: inline-flex;
        align-items: center;
        font-size: 11px;
        padding: 3px 7px;
        border-radius: 5px;
        font-weight: 600;
        white-space: nowrap;
    }

    .rch-green {
        color: #15803d;
        background: #dcfce7;
    }

    .rch-red {
        color: #b91c1c;
        background: #fee2e2;
    }

    .rch-amber {
        color: #92400e;
        background: #fef3c7;
    }

    .rch-blue {
        color: #1d4ed8;
        background: #dbeafe;
    }

    .rch-gray {
        color: #475569;
        background: #f1f5f9;
    }

    .rch-icon-box {
        padding: 7px;
        border-radius: 7px;
    }

    .rch-icon-box svg {
        width: 18px;
        height: 18px;
    }

    .rch-filters {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        gap: 8px;
        padding: 10px 12px;
    }

    .rch-field {
        display: flex;
        flex-direction: column;
        gap: 4px;
        min-width: 0;
    }

    .rch-field label {
        font-size: 11px;
        font-weight: 650;
        color: #475569;
    }

    .rch-input {
        width: 100%;
        min-height: 32px;
        padding: 5px 7px;
        font-size: 12px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        background: #fff;
    }

    .rch-actions {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 7px;
        padding: 0 12px 10px;
    }

    .rch-button {
        display: inline-flex;
        justify-content: center;
        align-items: center;
        gap: 5px;
        padding: 6px 9px;
        border-radius: 6px;
        border: 1px solid #cbd5e1;
        background: #fff;
        color: #334155;
        font-size: 11px;
        font-weight: 650;
        cursor: pointer;
        text-decoration: none;
        white-space: nowrap;
    }

    .rch-button:hover {
        background: #f1f5f9;
    }

    .rch-primary {
        background: #4f46e5;
        color: white;
        border-color: #4f46e5;
    }

    .rch-primary:hover {
        background: #4338ca;
    }

    .rch-scroll {
        width: 100%;
        overflow-x: auto;
    }

    .rch-table {
        width: 100%;
        min-width: 1150px;
        border-collapse: collapse;
        text-align: left;
        font-size: 12px;
    }

    .rch-table th {
        background: #f8fafc;
        padding: 9px 8px;
        font-size: 11px;
        font-weight: 700;
        white-space: nowrap;
        color: #475569;
        text-transform: uppercase;
    }

    .rch-table td {
        padding: 8px;
        border-bottom: 1px solid #edf1f5;
        vertical-align: middle;
    }

    .rch-table tbody tr:hover {
        background: #f8fafc;
    }

    .rch-name {
        font-weight: 700;
        color: #1e293b;
    }

    .rch-package-list {
        max-height: 170px;
        min-width: 235px;
        max-width: 310px;
        overflow-y: auto;
        padding-right: 5px;
    }

    .rch-package {
        border: 1px solid #e2e8f0;
        background: #fff;
        border-radius: 6px;
        padding: 7px;
        margin-bottom: 5px;
    }

    .rch-package-name {
        font-size: 11px;
        font-weight: 700;
        white-space: normal;
        overflow-wrap: anywhere;
    }

    .rch-package-dates {
        font-size: 10px;
        color: #64748b;
        margin-top: 3px;
    }

    .rch-package-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 5px;
    }

    .rch-history-row td {
        background: #f1f5f9;
        padding: 12px;
    }

    .rch-history-content {
        display: grid;
        grid-template-columns: repeat(
            auto-fit,
            minmax(260px, 1fr)
        );
        gap: 8px;
    }

    .rch-history-item {
        border: 1px solid #e2e8f0;
        background: white;
        border-radius: 8px;
        padding: 10px;
        white-space: normal;
        overflow-wrap: anywhere;
    }

    .rch-history-item audio {
        width: 100%;
        max-width: 340px;
        height: 35px;
        margin-top: 7px;
    }

    .rch-pagination {
        padding: 10px;
    }

    .rch-page [hidden] {
        display: none !important;
    }

    @media(max-width: 1100px) {

        .rch-cards,
        .rch-filters {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }
    }

    @media(max-width: 600px) {

        .rch-cards,
        .rch-filters {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }

</style>

<div class="rch-page">

    {{-- Page Header --}}

    <div class="rch-header">

        <div>

            <h1 class="rch-title">
                Renewal Call History
            </h1>

            <div class="rch-muted">
                Renewal customer calls and package details.
            </div>

        </div>

        <div style="display:flex; gap:6px;">

            <a
                href="{{ route('renewal-leads.index') }}"
                class="rch-button"
            >
                Renewal Leads
            </a>

            <a
                href="{{ route('renewal-call-history.index') }}"
                class="rch-button"
            >
                Refresh
            </a>

        </div>

    </div>


    {{-- Overview Cards --}}

    @foreach($overviewSections as $section)

        <div class="rch-panel">

            <div class="rch-panel-title">

                {{ $section['title'] }}

                @if($section['range'] === 'today')

                    <span class="rch-muted">
                        · {{ $today->format('d M Y') }}
                    </span>

                @endif

            </div>

            <div class="rch-cards">

                @foreach($overviewCards as $card)

                    @php

                        $params = array_merge(
                            $cardFilters,
                            [
                                'date_range' => $section['range'],
                            ]
                        );

                        if ($card['key'] === 'missed') {

                            $params['call_type'] = 'missed';

                        } elseif ($card['key'] !== 'total') {

                            $params['status'] = $card['key'];
                        }

                    @endphp

                    <a
                        href="{{ route('renewal-call-history.index', $params) }}#renewal-call-list"
                        class="rch-card"
                    >

                        <div>

                            <span class="rch-muted">

                                {{ $section['range'] === 'today'
                                    ? 'Today'
                                    : 'Total' }}

                                {{ $card['label'] }}

                            </span>

                            <strong class="rch-count">

                                {{ number_format(
                                    $section['counts'][$card['key']] ?? 0
                                ) }}

                            </strong>

                        </div>

                        <span class="rch-icon-box rch-{{ $card['color'] }}">

                            <i data-lucide="{{ $card['icon'] }}"></i>

                        </span>

                    </a>

                @endforeach

            </div>

        </div>

    @endforeach


    {{-- Filters --}}

    <div class="rch-panel">

        <div class="rch-panel-title">
            Filter Renewal Call History
        </div>

        <form
            method="GET"
            action="{{ route('renewal-call-history.index') }}"
        >

            @if(!empty($filters['renewal_lead_id']))

                <input
                    type="hidden"
                    name="renewal_lead_id"
                    value="{{ $filters['renewal_lead_id'] }}"
                >

            @endif

            <div class="rch-filters">

                {{-- Search --}}

                <div class="rch-field">

                    <label>Search Customer</label>

                    <input
                        name="search"
                        value="{{ $search }}"
                        placeholder="Name, mobile, lead ID"
                        class="rch-input"
                    >

                </div>


                {{-- Employee --}}

                @if($canFilterEmployees)

                    <div class="rch-field">

                        <label>Employee</label>

                        <select
                            name="user_id"
                            class="rch-input"
                        >

                            <option value="">
                                All Employees
                            </option>

                            @foreach($users as $employee)

                                <option
                                    value="{{ $employee->id }}"
                                    @selected(
                                        (string) $selectedUserId
                                        === (string) $employee->id
                                    )
                                >

                                    {{ $employee->name }}

                                </option>

                            @endforeach

                        </select>

                    </div>

                @endif


                {{-- Call Status --}}

                <div class="rch-field">

                    <label>Call Status</label>

                    <select
                        name="status"
                        class="rch-input"
                    >

                        <option value="">
                            All Statuses
                        </option>

                        @foreach($statuses as $status)

                            <option
                                value="{{ $status }}"
                                @selected($selectedStatus === $status)
                            >

                                {{ $statusLabel($status) }}

                            </option>

                        @endforeach

                    </select>

                </div>


                {{-- Customer Status --}}

                <div class="rch-field">

                    <label>Customer Status</label>

                    <select
                        name="customer_status"
                        class="rch-input"
                    >

                        <option value="">
                            All Customers
                        </option>

                        <option
                            value="active"
                            @selected($customerStatus === 'active')
                        >
                            Active
                        </option>

                        <option
                            value="inactive"
                            @selected($customerStatus === 'inactive')
                        >
                            Inactive
                        </option>

                    </select>

                </div>


                {{-- Packages --}}

                <div class="rch-field">

                    <label>Package Expiry</label>

                    <select
                        name="package"
                        class="rch-input"
                    >

                        <option value="">
                            All Packages
                        </option>

                        <option
                            value="expiring_soon"
                            @selected($packageFilter === 'expiring_soon')
                        >
                            Expiring in 30 Days
                        </option>

                        <option
                            value="expired_two_months"
                            @selected($packageFilter === 'expired_two_months')
                        >
                            Expired Before 2 Months
                        </option>

                    </select>

                </div>


                {{-- Date Range --}}

                <div class="rch-field">

                    <label>Date Range</label>

                    <select
                        name="date_range"
                        id="rch-date-range"
                        class="rch-input"
                    >

                        @foreach($dateRanges as $key => $label)

                            <option
                                value="{{ $key }}"
                                @selected($dateRange === $key)
                            >

                                {{ $label }}

                            </option>

                        @endforeach

                    </select>

                </div>


                {{-- Custom Dates --}}

                <div
                    class="rch-field"
                    data-rch-custom-date
                    @if($dateRange !== 'custom') hidden @endif
                >

                    <label>From Date</label>

                    <input
                        type="date"
                        name="date_from"
                        value="{{ $filters['date_from'] ?? '' }}"
                        class="rch-input"
                    >

                </div>

                <div
                    class="rch-field"
                    data-rch-custom-date
                    @if($dateRange !== 'custom') hidden @endif
                >

                    <label>To Date</label>

                    <input
                        type="date"
                        name="date_to"
                        value="{{ $filters['date_to'] ?? '' }}"
                        class="rch-input"
                    >

                </div>


                {{-- Direction --}}

                <div class="rch-field">

                    <label>Direction</label>

                    <select
                        name="direction"
                        class="rch-input"
                    >

                        <option value="">
                            All Directions
                        </option>

                        <option
                            value="incoming"
                            @selected(request('direction') === 'incoming')
                        >
                            Incoming
                        </option>

                        <option
                            value="outgoing"
                            @selected(request('direction') === 'outgoing')
                        >
                            Outgoing
                        </option>

                    </select>

                </div>


                {{-- Call Type --}}

                <div class="rch-field">

                    <label>Call Type</label>

                    <select
                        name="call_type"
                        class="rch-input"
                    >

                        <option value="">
                            All Call Types
                        </option>

                        @foreach([
                            'incoming',
                            'outgoing',
                            'missed',
                            'rejected'
                        ] as $type)

                            <option
                                value="{{ $type }}"
                                @selected(request('call_type') === $type)
                            >

                                {{ ucfirst($type) }}

                            </option>

                        @endforeach

                    </select>

                </div>


                {{-- Per Page --}}

                <div class="rch-field">

                    <label>Records Per Page</label>

                    <input
                        type="number"
                        name="per_page"
                        min="1"
                        max="500"
                        value="{{ $perPage }}"
                        class="rch-input"
                    >

                </div>

            </div>

            <div class="rch-actions">

                <button
                    type="submit"
                    class="rch-button rch-primary"
                >
                    Apply Filters
                </button>

                <a
                    href="{{ route('renewal-call-history.index') }}"
                    class="rch-button"
                >
                    Reset
                </a>

            </div>

        </form>

    </div>


    {{-- Call History Table --}}

    <div
        class="rch-panel"
        id="renewal-call-list"
    >

        <div class="rch-panel-title">

            <div class="rch-header">

                <div>

                    All Renewal Call History

                    <div class="rch-muted">

                        Showing
                        {{ $histories->firstItem() ?? 0 }}
                        –
                        {{ $histories->lastItem() ?? 0 }}
                        of
                        {{ number_format($histories->total()) }}
                        calls

                    </div>

                </div>

                <span class="rch-badge rch-blue">
                    Latest Calls First
                </span>

            </div>

        </div>

        <div class="rch-scroll">

            <table class="rch-table">

                <thead>

                    <tr>

                        <th>#</th>

                        <th>Customer</th>

                        <th>Employee</th>

                        <th>Call Type</th>

                        <th>Call Status</th>

                        <th>Latest Call Status</th>

                        <th>Packages</th>

                        <th>Call Date & Time</th>

                        <th>Duration / Calls</th>

                        <th>Action</th>

                    </tr>

                </thead>

                <tbody>

                    @forelse($histories as $call)

                        @php

                            $lead = $call->renewalLead;

                            $packages = $lead?->packages
                                ?? collect();

                            $callStatus = (string) $call->call_status;

                            $latestStatus = (string)
                                $call->latest_call_status;

                            $callDate = (
                                $call->call_at
                                ?? $call->created_at
                            )?->copy()
                                ->setTimezone($reportTimezone);

                            $mobile = $call->mobile
                                ?: $lead?->phone;

                            $customerState = match (
                                (string) $lead?->customer_status
                            ) {
                                '1' => 'Active',
                                '0', 'inactive' => 'Inactive',
                                'new' => 'New',
                                default => 'Unknown',
                            };

                        @endphp

                        <tr>

                            <td>

                                {{ $histories->firstItem() + $loop->index }}

                            </td>


                            {{-- Customer --}}

                            <td>

                                <div class="rch-name">

                                    {{ $lead?->business_name
                                        ?: $lead?->name
                                        ?: 'Customer unavailable' }}

                                </div>

                                <div class="rch-muted">

                                    {{ $mobile ?: '—' }}

                                </div>

                                <div class="rch-muted">

                                    {{ $lead?->city }}

                                    {{ $lead?->state
                                        ? ', '.$lead->state
                                        : '' }}

                                </div>

                                @if($lead)

                                    <span class="rch-badge rch-{{ $customerState === 'Active'
                                        ? 'green'
                                        : ($customerState === 'Inactive' ? 'red' : 'gray') }}">

                                        {{ $customerState }}

                                    </span>

                                @endif

                            </td>


                            {{-- Employee --}}

                            <td>

                                {{ $call->user?->name
                                    ?? 'Unknown User' }}

                            </td>


                            {{-- Call Type --}}

                            <td>

                                <span class="rch-badge rch-{{ $call->call_type === 'missed'
                                    ? 'red'
                                    : 'blue' }}">

                                    {{ ucwords(str_replace(
                                        '_',
                                        ' ',
                                        $call->call_type
                                            ?: $call->direction
                                            ?: 'CRM'
                                    )) }}

                                </span>

                                <div class="rch-muted">

                                    {{ ucfirst($call->direction ?? '') }}

                                </div>

                            </td>


                            {{-- Actual Call Status --}}

                            <td>

                                <span class="rch-badge rch-{{ $call->call_type === 'missed'
                                    ? 'red'
                                    : ($statusColors[$callStatus] ?? 'gray') }}">

                                    {{ $call->call_type === 'missed'
                                        ? 'Missed Call'
                                        : $statusLabel($callStatus) }}

                                </span>

                            </td>


                            {{-- Latest Call Status --}}

                            <td>

                                <span class="rch-badge rch-{{ $call->latest_call_type === 'missed'
                                    ? 'red'
                                    : ($statusColors[$latestStatus] ?? 'gray') }}">

                                    {{ $call->latest_call_type === 'missed'
                                        ? 'Missed Call'
                                        : $statusLabel($latestStatus) }}

                                </span>

                            </td>


                            {{-- All Customer Packages --}}

                            <td>

                                <div
                                    class="rch-name"
                                    style="margin-bottom:5px;"
                                >

                                    {{ $packages->count() }} Packages

                                </div>

                                <div class="rch-package-list">

                                    @forelse($packages as $package)

                                        @php

                                            $startDate = $package
                                                ->start_date
                                                ?->toDateString();

                                            $expiryDate = $package
                                                ->expiry_date
                                                ?->toDateString();

                                            $todayDate = $today
                                                ->toDateString();

                                            $packageStatus = match (true) {

                                                $expiryDate !== null
                                                    && $expiryDate < $todayDate
                                                    => 'expired',

                                                (string) $package->package_status !== '1'
                                                    => 'inactive',

                                                $startDate !== null
                                                    && $startDate > $todayDate
                                                    => 'upcoming',

                                                $startDate === null
                                                    || $expiryDate === null
                                                    => 'unknown',

                                                $expiryDate <= $today
                                                    ->addDays(30)
                                                    ->toDateString()
                                                    => 'expiring_soon',

                                                default => 'active',
                                            };

                                            $packageColor = match ($packageStatus) {

                                                'active' => 'green',

                                                'expired',
                                                'inactive' => 'red',

                                                'expiring_soon' => 'amber',

                                                'upcoming' => 'blue',

                                                default => 'gray',
                                            };

                                        @endphp

                                        <div class="rch-package">

                                            <div class="rch-package-top">

                                                <span class="rch-package-name">

                                                    {{ $package->package_name
                                                        ?: 'Package' }}

                                                </span>

                                                <span class="rch-badge rch-{{ $packageColor }}">

                                                    {{ ucwords(str_replace(
                                                        '_',
                                                        ' ',
                                                        $packageStatus
                                                    )) }}

                                                </span>

                                            </div>

                                            <div class="rch-package-dates">

                                                Start:

                                                {{ $package->start_date
                                                    ?->format('d M Y')
                                                    ?? '—' }}

                                            </div>

                                            <div class="rch-package-dates">

                                                Expiry:

                                                <strong>

                                                    {{ $package->expiry_date
                                                        ?->format('d M Y')
                                                        ?? '—' }}

                                                </strong>

                                            </div>

                                            <div class="rch-package-dates">

                                                Price:

                                                ₹{{ number_format(
                                                    (float) (
                                                        $package->selling_price
                                                        ?? $package->package_price
                                                        ?? 0
                                                    ),
                                                    2
                                                ) }}

                                            </div>

                                        </div>

                                    @empty

                                        <span class="rch-muted">
                                            No packages available
                                        </span>

                                    @endforelse

                                </div>

                            </td>


                            {{-- Date And Time --}}

                            <td>

                                <div class="rch-name">

                                    {{ $callDate?->format('d M Y') ?? '—' }}

                                </div>

                                <div class="rch-muted">

                                    {{ $callDate?->format('h:i:s A') }}

                                </div>

                            </td>


                            {{-- Duration And Call Count --}}

                            <td>

                                <div class="rch-name">

                                    {{ $formatDuration(
                                        $call->call_duration
                                    ) }}

                                </div>

                                <div class="rch-muted">

                                    {{ $lead
                                        ? $lead->call_histories_count
                                        : 1 }}

                                    Calls

                                </div>

                            </td>


                            {{-- Actions --}}

                            <td>

                                <button
                                    type="button"
                                    class="rch-button"
                                    data-rch-history="{{ $call->id }}"
                                    data-url="{{ route(
                                        'renewal-call-history.history',
                                        ['history' => $call->id]
                                    ) }}"
                                    aria-expanded="false"
                                >

                                    View History

                                </button>

                                @if($call->recording)

                                    <div style="margin-top:5px;">

                                        <a
                                            class="rch-button"
                                            href="{{ route(
                                                'renewal-call-history.recording',
                                                ['history' => $call->id]
                                            ) }}"
                                            target="_blank"
                                            rel="noopener"
                                        >

                                            Recording

                                        </a>

                                    </div>

                                @endif

                            </td>

                        </tr>


                        {{-- Expandable Call History --}}

                        <tr
                            id="rch-history-row-{{ $call->id }}"
                            class="rch-history-row"
                            hidden
                        >

                            <td colspan="10">

                                <div
                                    id="rch-history-content-{{ $call->id }}"
                                    class="rch-history-content"
                                ></div>

                            </td>

                        </tr>

                    @empty

                        <tr>

                            <td
                                colspan="10"
                                style="text-align:center; padding:35px;"
                            >

                                No renewal call history found.

                            </td>

                        </tr>

                    @endforelse

                </tbody>

            </table>

        </div>

        <div class="rch-pagination">

            {{ $histories->links() }}

        </div>

    </div>

</div>


<script>

document.addEventListener('DOMContentLoaded', function () {

    const dateRange = document.getElementById(
        'rch-date-range'
    );

    function updateCustomDates() {

        document.querySelectorAll(
            '[data-rch-custom-date]'
        ).forEach(function (field) {

            const custom = dateRange?.value === 'custom';

            field.hidden = !custom;

            const input = field.querySelector('input');

            if (input) {

                input.disabled = !custom;

                input.required = custom;
            }
        });
    }

    dateRange?.addEventListener(
        'change',
        updateCustomDates
    );

    updateCustomDates();


    /*
    |--------------------------------------------------------------------------
    | Format Call Duration
    |--------------------------------------------------------------------------
    */

    function formatDuration(value) {

        const seconds = Math.max(
            0,
            Number(value) || 0
        );

        return [

            Math.floor(seconds / 3600),

            Math.floor((seconds % 3600) / 60),

            Math.floor(seconds % 60)

        ].map(
            value => String(value).padStart(2, '0')
        ).join(':');
    }


    /*
    |--------------------------------------------------------------------------
    | Render Renewal History
    |--------------------------------------------------------------------------
    */

    async function loadHistory(
        url,
        container,
        append = false
    ) {

        const requestId = String(
            Number(container.dataset.requestId || 0) + 1
        );

        container.dataset.requestId = requestId;

        if (!append) {

            container.querySelectorAll('audio')
                .forEach(audio => audio.pause());

            container.textContent = 'Loading history...';
        }

        try {

            const response = await fetch(url, {

                credentials: 'same-origin',

                headers: {

                    'Accept': 'application/json',

                    'X-Requested-With': 'XMLHttpRequest',
                }
            });

            if (!response.ok) {

                throw new Error(
                    'Unable to load renewal call history.'
                );
            }

            const result = await response.json();

            if (
                container.dataset.requestId !== requestId
            ) {
                return;
            }

            if (!append) {

                container.replaceChildren();
            }

            container.querySelector(
                '.rch-load-more'
            )?.remove();

            if (!result.data?.length) {

                if (!append) {

                    container.textContent =
                        'No call history available.';
                }

                return;
            }

            result.data.forEach(function (call) {

                const item = document.createElement('div');

                item.className = 'rch-history-item';

                const heading = document.createElement('div');

                heading.className = 'rch-name';

                heading.textContent =
                    call.employee || 'Unknown User';

                item.appendChild(heading);

                const status = document.createElement('span');

                const value = String(
                    call.call_status || ''
                );

                status.className = 'rch-badge';

                if (
                    call.call_type === 'missed'
                    || value === 'missed'
                ) {

                    status.textContent = 'MISSED CALL';

                    status.classList.add('rch-red');

                } else {

                    status.textContent = value
                        .replaceAll('_', ' ')
                        .toUpperCase();

                    if ([
                        'interested',
                        'demo_sent',
                        'converted',
                        'answered',
                        'completed'
                    ].includes(value)) {

                        status.classList.add('rch-green');

                    } else if ([
                        'not_interested',
                        'rejected'
                    ].includes(value)) {

                        status.classList.add('rch-red');

                    } else {

                        status.classList.add('rch-amber');
                    }
                }

                item.appendChild(status);

                const details = document.createElement('div');

                details.className = 'rch-muted';

                details.style.marginTop = '6px';

                details.textContent =
                    (call.date || '—')
                    + ' | '
                    + (call.mobile || '—')
                    + ' | '
                    + (call.call_type || call.direction || '—')
                    + ' | Duration: '
                    + formatDuration(call.duration);

                item.appendChild(details);

                if (call.remarks) {

                    const remarks = document.createElement('div');

                    remarks.style.marginTop = '6px';

                    remarks.textContent =
                        'Remarks: ' + call.remarks;

                    item.appendChild(remarks);
                }

                if (call.recording_url) {

                    const audio = document.createElement('audio');

                    audio.controls = true;

                    audio.preload = 'none';

                    audio.src = call.recording_url;

                    audio.addEventListener('play', function () {

                        document.querySelectorAll('audio')
                            .forEach(function (other) {

                                if (other !== audio) {

                                    other.pause();
                                }
                            });
                    });

                    item.appendChild(audio);

                } else {

                    const message = document.createElement('div');

                    message.className = 'rch-muted';

                    message.style.marginTop = '6px';

                    message.textContent =
                        'No recording available';

                    item.appendChild(message);
                }

                container.appendChild(item);
            });

            if (result.next_page_url) {

                const more = document.createElement('button');

                more.type = 'button';

                more.className = 'rch-button rch-load-more';

                more.textContent = 'Load Older Calls';

                more.addEventListener('click', function () {

                    more.disabled = true;

                    loadHistory(
                        result.next_page_url,
                        container,
                        true
                    ).finally(function () {

                        more.disabled = false;
                    });
                });

                container.appendChild(more);
            }

        } catch (error) {

            if (
                container.dataset.requestId !== requestId
            ) {
                return;
            }

            if (!append) {

                container.textContent = error.message;

            } else {

                const message = document.createElement('div');

                message.textContent = error.message;

                container.appendChild(message);
            }
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Open And Close Call History
    |--------------------------------------------------------------------------
    */

    document.querySelectorAll(
        '[data-rch-history]'
    ).forEach(function (button) {

        button.addEventListener('click', function () {

            const id = button.dataset.rchHistory;

            const row = document.getElementById(
                'rch-history-row-' + id
            );

            const container = document.getElementById(
                'rch-history-content-' + id
            );

            if (!row || !container) {
                return;
            }

            if (!row.hidden) {

                row.hidden = true;

                button.textContent = 'View History';

                button.setAttribute(
                    'aria-expanded',
                    'false'
                );

                container.querySelectorAll('audio')
                    .forEach(audio => audio.pause());

                return;
            }

            row.hidden = false;

            button.textContent = 'Hide History';

            button.setAttribute(
                'aria-expanded',
                'true'
            );

            loadHistory(
                button.dataset.url,
                container
            );
        });
    });

});

</script>

@endsection