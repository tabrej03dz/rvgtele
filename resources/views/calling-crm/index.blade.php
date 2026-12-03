@extends('layouts.crm')

@section('title', 'Call History')

@section('content')

@php

    $dateRanges = [
        'all' => 'All Time',
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'last_7_days' => 'Last 7 Days',
        'last_30_days' => 'Last 30 Days',
        'custom' => 'Custom Date Range',
    ];

    $statusLabels = [
        'answered' => 'Answered',
        'completed' => 'Completed',
        'not_answered' => 'Not Answered',
        'not_answer' => 'Not Answered',
        'no_answer' => 'Not Answered',
        'demo_sent' => 'Demo Sent',
        'not_interested' => 'Not Interested',
        'busy' => 'Busy',
        'missed' => 'Missed',
        'rejected' => 'Rejected',
        'pending' => 'Pending',
        'converted' => 'Converted',
    ];

    $statusColors = [
        'answered' => 'green',
        'completed' => 'green',
        'demo_sent' => 'green',
        'converted' => 'green',
        'not_answered' => 'amber',
        'not_answer' => 'amber',
        'no_answer' => 'amber',
        'missed' => 'amber',
        'busy' => 'amber',
        'not_interested' => 'red',
        'rejected' => 'red',
        'pending' => 'gray',
    ];

    $overviewCards = [
        [
            'key' => 'demo_sent',
            'label' => 'Demo Sent',
            'status' => 'demo_sent',
            'color' => 'green',
            'icon' => 'send',
        ],
        [
            'key' => 'total',
            'label' => 'Total Calling',
            'status' => null,
            'color' => 'blue',
            'icon' => 'phone',
        ],
        [
            'key' => 'not_answered',
            'label' => 'Not Answered',
            'status' => 'not_answered',
            'color' => 'amber',
            'icon' => 'phone-missed',
        ],
        [
            'key' => 'not_interested',
            'label' => 'Not Interested',
            'status' => 'not_interested',
            'color' => 'red',
            'icon' => 'ban',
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

    $statusLabel = function ($status) use ($statusLabels) {

        if (!$status) {
            return '—';
        }

        return $statusLabels[$status]
            ?? ucwords(str_replace('_', ' ', $status));
    };

    $formatDuration = function ($duration) {

        if ($duration === null) {
            return '—';
        }

        $seconds = max(0, (int) $duration);

        return sprintf(
            '%02d:%02d:%02d',
            intdiv($seconds, 3600),
            intdiv($seconds % 3600, 60),
            $seconds % 60
        );
    };

    $isDialedCall = function ($call) {

        return filled($call->mobile)
            && in_array(
                $call->direction,
                ['incoming', 'outgoing'],
                true
            );
    };

@endphp

<style>

    .calling-report {
        display: grid;
        gap: 16px;
        color: #18233c;
    }

    .calling-report * {
        box-sizing: border-box;
    }

    .calling-report .cr-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
    }

    .calling-report .cr-title {
        font-size: 24px;
        font-weight: 750;
        margin: 0;
    }

    .calling-report .cr-subtitle {
        font-size: 13px;
        color: #64748b;
        margin: 4px 0 0;
    }

    .calling-report .cr-panel {
        border: 1px solid #e1e7ef;
        background: #fff;
        border-radius: 12px;
        overflow: hidden;
    }

    .calling-report .cr-panel-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        padding: 12px 16px;
        gap: 10px;
        border-bottom: 1px solid #e9eef5;
    }

    .calling-report .cr-panel-title {
        font-size: 15px;
        font-weight: 700;
        margin: 0;
    }

    .calling-report .cr-cards {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 12px;
        padding: 12px;
    }

    .calling-report .cr-card {
        display: flex;
        align-items: center;
        justify-content: space-between;
        border: 1px solid #e3e9f1;
        border-radius: 10px;
        padding: 14px;
        min-width: 0;
        text-decoration: none;
        color: inherit;
        transition: 0.2s;
    }

    .calling-report .cr-card:hover {
        border-color: #818cf8;
        transform: translateY(-2px);
    }

    .calling-report .cr-card-label {
        color: #64748b;
        font-size: 12px;
        font-weight: 600;
    }

    .calling-report .cr-card-number {
        display: block;
        font-size: 25px;
        line-height: 1.3;
        font-weight: 750;
        margin-top: 4px;
    }

    .calling-report .cr-card-icon {
        padding: 10px;
        border-radius: 10px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
    }

    .calling-report .cr-green {
        color: #15803d;
        background: #dcfce7;
    }

    .calling-report .cr-blue {
        color: #1d4ed8;
        background: #dbeafe;
    }

    .calling-report .cr-amber {
        color: #92400e;
        background: #fef3c7;
    }

    .calling-report .cr-red {
        color: #b91c1c;
        background: #fee2e2;
    }

    .calling-report .cr-gray {
        color: #475569;
        background: #f1f5f9;
    }

    .calling-report .cr-filters {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 12px;
        padding: 16px;
    }

    .calling-report .cr-field {
        display: flex;
        flex-direction: column;
        gap: 5px;
        min-width: 0;
    }

    .calling-report .cr-field label {
        font-size: 12px;
        font-weight: 650;
        color: #475569;
    }

    .calling-report .cr-input {
        width: 100%;
        border: 1px solid #dce3ec;
        border-radius: 7px;
        background: #fff;
        min-height: 36px;
        padding: 7px 10px;
        font-size: 13px;
        outline: none;
    }

    .calling-report .cr-input:focus {
        border-color: #6366f1;
        box-shadow: 0 0 0 2px #6366f120;
    }

    .calling-report .cr-actions {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        padding: 0 16px 16px;
    }

    .calling-report .cr-button {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 5px;
        border-radius: 7px;
        padding: 7px 11px;
        font-size: 12px;
        font-weight: 650;
        border: 1px solid #dce3ec;
        background: #fff;
        color: #334155;
        text-decoration: none;
        cursor: pointer;
        white-space: nowrap;
    }

    .calling-report .cr-button:hover {
        background: #f1f5f9;
    }

    .calling-report .cr-primary {
        background: #4f46e5;
        border-color: #4f46e5;
        color: #fff;
    }

    .calling-report .cr-primary:hover {
        background: #4338ca;
    }

    .calling-report .cr-export {
        background: #15803d;
        border-color: #15803d;
        color: #fff;
    }

    .calling-report .cr-export:hover {
        background: #166534;
    }

    .calling-report .cr-icon {
        width: 15px;
        height: 15px;
    }

    .calling-report .cr-scroll {
        width: 100%;
        overflow-x: auto;
    }

    .calling-report .cr-table {
        width: 100%;
        min-width: 1250px;
        border-collapse: collapse;
        text-align: left;
        font-size: 13px;
    }

    .calling-report .cr-table th {
        background: #f8fafc;
        font-size: 11px;
        font-weight: 750;
        text-transform: uppercase;
        letter-spacing: 0.3px;
        color: #475569;
        padding: 12px 10px;
        white-space: nowrap;
    }

    .calling-report .cr-table td {
        border-bottom: 1px solid #edf1f6;
        padding: 12px 10px;
        vertical-align: middle;
    }

    .calling-report .cr-table tbody tr:hover {
        background: #f8fafc;
    }

    .calling-report .cr-person {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .calling-report .cr-avatar {
        width: 32px;
        height: 32px;
        border-radius: 9px;
        background: #e0e7ff;
        color: #4338ca;
        font-size: 14px;
        font-weight: 750;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .calling-report .cr-user-avatar {
        color: #0f766e;
        background: #ccfbf1;
    }

    .calling-report .cr-name {
        font-weight: 650;
        color: #1e293b;
        display: block;
    }

    .calling-report .cr-detail {
        display: block;
        color: #64748b;
        font-size: 11px;
        margin-top: 3px;
    }

    .calling-report .cr-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 4px 8px;
        border-radius: 6px;
        font-size: 11px;
        font-weight: 650;
        white-space: nowrap;
    }

    .calling-report .cr-mobile {
        font-weight: 650;
        color: #1d4ed8;
        white-space: nowrap;
        text-decoration: none;
    }

    .calling-report .cr-row-actions {
        display: flex;
        align-items: center;
        gap: 6px;
    }

    .calling-report .cr-pagination {
        padding: 14px;
    }

    .calling-report .cr-empty {
        text-align: center;
        padding: 40px !important;
        color: #64748b;
    }

    .calling-report .cr-inactive-users {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 7px;
        padding: 9px 14px;
        background: #fff7ed;
        border-bottom: 1px solid #fed7aa;
    }

    .calling-report .cr-inactive-users[hidden] {
        display: none;
    }

    .calling-report .cr-inactive-label {
        color: #9a3412;
        font-size: 12px;
    }

    .calling-report .cr-inactive-list {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        padding: 0;
        margin: 0;
        list-style: none;
    }

    .calling-report .cr-inactive-name {
        font-size: 11px;
        padding: 4px 7px;
        background: #ffedd5;
        color: #9a3412;
        border-radius: 5px;
    }

    .calling-report [hidden] {
        display: none !important;
    }

    @media(max-width: 1000px) {

        .calling-report .cr-cards,
        .calling-report .cr-filters {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }

    }

    @media(max-width: 540px) {

        .calling-report .cr-filters {
            grid-template-columns: 1fr;
        }

        .calling-report .cr-card {
            padding: 10px;
        }

        .calling-report .cr-card-number {
            font-size: 21px;
        }

    }

</style>

<div class="calling-report">

    {{-- Page Header --}}

    <header class="cr-header">

        <div>

            <h1 class="cr-title">
                Call History
            </h1>

            <p class="cr-subtitle">
                All CRM and dialed calls in actual calling order.
            </p>

        </div>

        <a href="{{ route('calling-crm.index') }}"
            class="cr-button">

            <i data-lucide="refresh-cw"
                class="cr-icon"></i>

            Refresh

        </a>

    </header>


    {{-- Calling Overview Cards --}}

    @foreach($overviewSections as $section)

        <section class="cr-panel">

            <div class="cr-panel-header">

                <h2 class="cr-panel-title">
                    {{ $section['title'] }}
                </h2>

                @if($section['range'] === 'today')

                    <span class="cr-subtitle">

                        {{ $today->format('d M Y, l') }}

                    </span>

                @else

                    <span class="cr-subtitle">

                        All Time

                    </span>

                @endif

            </div>

            <div class="cr-cards">

                @foreach($overviewCards as $card)

                    @php

                        $params = array_merge(
                            $cardFilters,
                            [
                                'date_range' => $section['range'],
                            ]
                        );

                        if ($card['status'] !== null) {

                            $params['status'] = $card['status'];
                        }

                    @endphp

                    <a href="{{ route('calling-crm.index', $params) }}#calling-leads"
                        class="cr-card">

                        <div>

                            <span class="cr-card-label">

                                {{ $section['range'] === 'today' ? 'Today' : 'Total' }}

                                {{ $card['label'] }}

                            </span>

                            <strong class="cr-card-number">

                                {{ number_format($section['counts'][$card['key']] ?? 0) }}

                            </strong>

                        </div>

                        <span class="cr-card-icon cr-{{ $card['color'] }}">

                            <i data-lucide="{{ $card['icon'] }}"></i>

                        </span>

                    </a>

                @endforeach

            </div>

        </section>

    @endforeach


    {{-- Filters --}}

    <section class="cr-panel">

        <div class="cr-panel-header">

            <h2 class="cr-panel-title">
                Filter Call History
            </h2>

        </div>

        <form method="GET"
            action="{{ route('calling-crm.index') }}">

            @if(!empty($filters['lead_id']))

                <input type="hidden"
                    name="lead_id"
                    value="{{ $filters['lead_id'] }}">

            @endif

            <div class="cr-filters">

                {{-- Search --}}

                <div class="cr-field">

                    <label>
                        Search
                    </label>

                    <input type="text"
                        name="search"
                        value="{{ $search }}"
                        class="cr-input"
                        placeholder="Name, mobile, employee, lead ID">

                </div>


                {{-- Category --}}

                <div class="cr-field">

                    <label>
                        Category
                    </label>

                    <select name="category"
                        class="cr-input">

                        <option value="">
                            All Categories
                        </option>

                        @foreach($categories as $category)

                            <option value="{{ $category->id }}"
                                @selected(
                                    (string) ($filters['category'] ?? '')
                                    === (string) $category->id
                                )>

                                {{ $category->name }}

                            </option>

                        @endforeach

                    </select>

                </div>


                {{-- Call Status --}}

                <div class="cr-field">

                    <label>
                        Call Status
                    </label>

                    <select name="status"
                        class="cr-input">

                        <option value="">
                            All Statuses
                        </option>

                        @foreach($statuses as $status)

                            <option value="{{ $status }}"
                                @selected($selectedStatus === $status)>

                                {{ $statusLabel($status) }}

                            </option>

                        @endforeach

                    </select>

                </div>


                {{-- Employee --}}

                @if($isSuperAdmin)

                    <div class="cr-field">

                        <label>
                            Employee
                        </label>

                        <select name="user_id"
                            class="cr-input">

                            <option value="">
                                All Employees
                            </option>

                            @foreach($users as $employee)

                                <option value="{{ $employee->id }}"
                                    @selected(
                                        (string) $selectedUserId
                                        === (string) $employee->id
                                    )>

                                    {{ $employee->name }}

                                </option>

                            @endforeach

                        </select>

                    </div>

                @endif


                {{-- Date Range --}}

                <div class="cr-field">

                    <label>
                        Date Range
                    </label>

                    <select name="date_range"
                        id="cr-date-range"
                        class="cr-input">

                        @foreach($dateRanges as $value => $label)

                            <option value="{{ $value }}"
                                @selected($dateRange === $value)>

                                {{ $label }}

                            </option>

                        @endforeach

                    </select>

                </div>


                {{-- Custom Date From --}}

                <div class="cr-field"
                    data-custom-date
                    @if($dateRange !== 'custom') hidden @endif>

                    <label>
                        From Date
                    </label>

                    <input type="date"
                        name="date_from"
                        value="{{ $filters['date_from'] ?? '' }}"
                        class="cr-input">

                </div>


                {{-- Custom Date To --}}

                <div class="cr-field"
                    data-custom-date
                    @if($dateRange !== 'custom') hidden @endif>

                    <label>
                        To Date
                    </label>

                    <input type="date"
                        name="date_to"
                        value="{{ $filters['date_to'] ?? '' }}"
                        class="cr-input">

                </div>


                {{-- Call Source --}}

                <div class="cr-field">

                    <label>
                        Call Source
                    </label>

                    <select name="call_source"
                        class="cr-input">

                        <option value="all"
                            @selected($callSource === 'all')>

                            All Calls (CRM + Dialed)

                        </option>

                        <option value="crm"
                            @selected($callSource === 'crm')>

                            CRM Calls

                        </option>

                        <option value="dialed"
                            @selected($callSource === 'dialed')>

                            Dialed Calls

                        </option>

                    </select>

                </div>


                {{-- Direction --}}

                <div class="cr-field">

                    <label>
                        Direction
                    </label>

                    <select name="direction"
                        class="cr-input">

                        <option value="">
                            All Directions
                        </option>

                        <option value="incoming"
                            @selected(
                                ($filters['direction'] ?? '') === 'incoming'
                            )>

                            Incoming

                        </option>

                        <option value="outgoing"
                            @selected(
                                ($filters['direction'] ?? '') === 'outgoing'
                            )>

                            Outgoing

                        </option>

                    </select>

                </div>


                {{-- Call Type --}}

                <div class="cr-field">

                    <label>
                        Call Type
                    </label>

                    <select name="call_type"
                        class="cr-input">

                        <option value="">
                            All Call Types
                        </option>

                        @foreach(['incoming', 'outgoing', 'missed', 'rejected'] as $type)

                            <option value="{{ $type }}"
                                @selected(
                                    ($filters['call_type'] ?? '') === $type
                                )>

                                {{ ucfirst($type) }}

                            </option>

                        @endforeach

                    </select>

                </div>


                {{-- Records Per Page --}}

                <div class="cr-field">

                    <label>
                        Records Per Page
                    </label>

                    <input type="number"
                        name="per_page"
                        min="1"
                        max="{{ $maxPerPage }}"
                        value="{{ $perPage }}"
                        class="cr-input">

                </div>

            </div>


            {{-- Filter Buttons --}}

            <div class="cr-actions">

                <label style="display:flex; align-items:center; gap:6px; font-size:13px; margin-right:10px;">

                    <input type="checkbox"
                        name="without_lead"
                        value="1"
                        @checked($withoutLead)>

                    Without Lead Only

                </label>

                <button type="submit"
                    class="cr-button cr-primary">

                    <i data-lucide="filter"
                        class="cr-icon"></i>

                    Apply Filters

                </button>

                <button type="submit"
                    name="export_leads"
                    value="1"
                    class="cr-button cr-export">

                    <i data-lucide="download"
                        class="cr-icon"></i>

                    Export Leads

                </button>

                <a href="{{ route('calling-crm.index') }}"
                    class="cr-button">

                    <i data-lucide="rotate-ccw"
                        class="cr-icon"></i>

                    Reset

                </a>

            </div>

        </form>

    </section>


    {{-- Unified Call History Table --}}

    <section class="cr-panel"
        id="calling-leads">

        <div class="cr-panel-header">

            <div>

                <h2 class="cr-panel-title">

                    All Call History

                </h2>

                <p class="cr-subtitle">

                    Showing

                    {{ $histories->firstItem() ?? 0 }}

                    –

                    {{ $histories->lastItem() ?? 0 }}

                    of

                    {{ number_format($histories->total()) }}

                    calls

                </p>

            </div>

            <div class="cr-badge cr-blue">

                <i data-lucide="history"
                    class="cr-icon"></i>

                Latest Calls First

            </div>

        </div>


        {{-- Inactive Employees --}}

        @if($isSuperAdmin)

            @php

                $activityParams = [
                    'activity_only' => 1,
                ];

                if ($selectedUserId !== null) {

                    $activityParams['user_id'] = $selectedUserId;
                }

            @endphp

            <div id="calling-inactive-users"
                class="cr-inactive-users"
                data-url="{{ route('calling-crm.index', $activityParams) }}"
                @if(empty($inactiveCallers)) hidden @endif>

                <strong class="cr-inactive-label">

                    No call logged in last 10 min

                </strong>

                <ul class="cr-inactive-list">

                    @foreach($inactiveCallers as $caller)

                        <li class="cr-inactive-name">

                            {{ $caller['name'] }}

                            ·

                            {{ $caller['duration'] }}

                        </li>

                    @endforeach

                </ul>

            </div>

        @endif


        {{-- Main Table --}}

        <div class="cr-scroll">

            <table class="cr-table">

                <thead>

                    <tr>

                        <th>#</th>

                        <th>Lead / Customer</th>

                        <th>Mobile</th>

                        <th>Category</th>

                        <th>Employee</th>

                        <th>Call Source</th>

                        <th>Call Status</th>

                        <th>Call Date & Time</th>

                        <th>Calls</th>

                        <th>Duration</th>

                        <th>Action</th>

                    </tr>

                </thead>

                <tbody>

                    @forelse($histories as $call)

                        @php

                            $lead = $call->lead;

                            $employee = $call->user;

                            $leadName = $lead?->name
                                ?: (
                                    $call->lead_id
                                        ? 'Lead unavailable'
                                        : 'Without Lead'
                                );

                            $employeeName = $employee?->name
                                ?: 'Unknown User';

                            $mobile = $call->mobile
                                ?: $lead?->mobile;

                            $categoryName = $lead?->leadCategory?->name
                                ?: '—';

                            $callStatus = (string) $call->call_status;

                            $dialed = $isDialedCall($call);

                            $callDate = (
                                $call->call_at
                                    ?? $call->created_at
                            )?->copy()->setTimezone($reportTimezone);

                            $callCount = $lead
                                ? (int) $lead->call_histories_count
                                : 1;

                            $rowId = 'call-details-' . $call->id;

                            $canSetReminder = $lead
                                && !$lead->trashed()
                                && auth()->user()->is_active
                                && (
                                    $isSuperAdmin
                                    || (int) $lead->assigned_to
                                        === (int) auth()->id()
                                );

                        @endphp

                        <tr>

                            {{-- Serial Number --}}

                            <td>

                                {{ $histories->firstItem() + $loop->index }}

                            </td>


                            {{-- Lead Name --}}

                            <td>

                                <div class="cr-person">

                                    <span class="cr-avatar">

                                        {{ mb_strtoupper(mb_substr($leadName, 0, 1)) }}

                                    </span>

                                    <div>

                                        <strong class="cr-name">

                                            {{ $leadName }}

                                        </strong>

                                        @if($call->lead_id)

                                            <span class="cr-detail">

                                                Lead ID: {{ $call->lead_id }}

                                            </span>

                                        @else

                                            <span class="cr-badge cr-amber">

                                                No Lead

                                            </span>

                                        @endif

                                    </div>

                                </div>

                            </td>


                            {{-- Mobile --}}

                            <td>

                                @if($mobile)

                                    <a href="tel:{{ preg_replace('/[^0-9+]/', '', $mobile) }}"
                                        class="cr-mobile">

                                        {{ $mobile }}

                                    </a>

                                @else

                                    —

                                @endif

                            </td>


                            {{-- Category --}}

                            <td>

                                <span class="cr-badge cr-gray">

                                    {{ $categoryName }}

                                </span>

                            </td>


                            {{-- Actual Calling Employee --}}

                            <td>

                                <div class="cr-person">

                                    <span class="cr-avatar cr-user-avatar">

                                        {{ mb_strtoupper(mb_substr($employeeName, 0, 1)) }}

                                    </span>

                                    <div>

                                        <strong class="cr-name">

                                            {{ $employeeName }}

                                        </strong>

                                        <span class="cr-detail">

                                            User ID: {{ $call->user_id ?? '—' }}

                                        </span>

                                    </div>

                                </div>

                            </td>


                            {{-- Call Source --}}

                            <td>

                                @if($dialed)

                                    <span class="cr-badge cr-blue">

                                        <i data-lucide="phone"
                                            class="cr-icon"></i>

                                        Dialed

                                    </span>

                                @else

                                    <span class="cr-badge cr-gray">

                                        <i data-lucide="headset"
                                            class="cr-icon"></i>

                                        CRM

                                    </span>

                                @endif

                                @if($call->direction)

                                    <span class="cr-detail">

                                        {{ ucfirst($call->direction) }}

                                    </span>

                                @endif

                            </td>


                            {{-- Actual Call Status --}}

                            <td>

                                <span class="cr-badge cr-{{ $statusColors[$callStatus] ?? 'gray' }}">

                                    {{ $statusLabel($callStatus) }}

                                </span>

                            </td>


                            {{-- Actual Call Date and Time --}}

                            <td>

                                @if($callDate)

                                    <time datetime="{{ $callDate->toIso8601String() }}">

                                        {{ $callDate->format('d M Y') }}

                                        <span class="cr-detail">

                                            {{ $callDate->format('h:i:s A') }}

                                        </span>

                                    </time>

                                @else

                                    —

                                @endif

                            </td>


                            {{-- Total Lead Calls --}}

                            <td>

                                <span class="cr-badge cr-gray">

                                    {{ number_format($callCount) }}

                                    {{ $callCount === 1 ? 'Call' : 'Calls' }}

                                </span>

                            </td>


                            {{-- Current Call Duration --}}

                            <td>

                                <span class="cr-badge cr-green">

                                    <i data-lucide="clock-3"
                                        class="cr-icon"></i>

                                    {{ $formatDuration($call->call_duration) }}

                                </span>

                            </td>


                            {{-- Action Buttons --}}

                            <td>

                                <div class="cr-row-actions">

                                    @if($canSetReminder)

                                        <button type="button"
                                            class="cr-button"
                                            data-set-call-reminder
                                            data-reminder-url="{{ route('calling-crm.reminders.store', ['lead' => $lead->id]) }}"
                                            data-lead-name="{{ $leadName }}"
                                            aria-haspopup="dialog">

                                            <i data-lucide="bell-plus"
                                                class="cr-icon"></i>

                                            Set Reminder

                                        </button>

                                    @endif


                                    <button type="button"
                                        class="cr-button"
                                        data-call-details="{{ $rowId }}"
                                        aria-controls="{{ $rowId }}"
                                        aria-expanded="false">

                                        <i data-lucide="history"
                                            class="cr-icon"></i>

                                        View History

                                    </button>

                                </div>

                            </td>

                        </tr>


                        {{-- Expanded Call Details --}}

                        <tr id="{{ $rowId }}"
                            hidden>

                            <td colspan="11"
                                style="background:#f8fafc; padding:16px;">

                                <div style="display:grid; gap:12px;">

                                    <strong>

                                        Call Details

                                    </strong>

                                    <div style="display:flex; flex-wrap:wrap; gap:25px;">

                                        <div>

                                            <span class="cr-detail">

                                                Call History ID

                                            </span>

                                            <strong>

                                                {{ $call->id }}

                                            </strong>

                                        </div>

                                        <div>

                                            <span class="cr-detail">

                                                Direction

                                            </span>

                                            <strong>

                                                {{ $call->direction ? ucfirst($call->direction) : '—' }}

                                            </strong>

                                        </div>

                                        <div>

                                            <span class="cr-detail">

                                                Call Type

                                            </span>

                                            <strong>

                                                {{ $call->call_type ? ucfirst($call->call_type) : '—' }}

                                            </strong>

                                        </div>

                                        <div>

                                            <span class="cr-detail">

                                                Duration

                                            </span>

                                            <strong>

                                                {{ $formatDuration($call->call_duration) }}

                                            </strong>

                                        </div>

                                        <div>

                                            <span class="cr-detail">

                                                Call Status

                                            </span>

                                            <strong>

                                                {{ $statusLabel($callStatus) }}

                                            </strong>

                                        </div>

                                    </div>

                                    <div>

                                        <span class="cr-detail">

                                            Remarks

                                        </span>

                                        <p style="margin:5px 0; white-space:pre-wrap;">{{ $call->remarks ?: 'No remarks' }}</p>

                                    </div>

                                    @if($call->lead_id)

                                        <div>

                                            <a href="{{ route('calling-crm.index', ['lead_id' => $call->lead_id]) }}#calling-leads"
                                                class="cr-button cr-primary">

                                                View Complete Lead History

                                            </a>

                                        </div>

                                    @elseif($mobile)

                                        <div>

                                            <a href="{{ route('calling-crm.index', ['search' => $mobile, 'without_lead' => 1]) }}#calling-leads"
                                                class="cr-button cr-primary">

                                                View Number History

                                            </a>

                                        </div>

                                    @endif

                                </div>

                            </td>

                        </tr>

                    @empty

                        <tr>

                            <td colspan="11"
                                class="cr-empty">

                                No call history found.

                            </td>

                        </tr>

                    @endforelse

                </tbody>

            </table>

        </div>


        {{-- Pagination --}}

        @if($histories->hasPages())

            <div class="cr-pagination">

                {{ $histories->fragment('calling-leads')->onEachSide(1)->links() }}

            </div>

        @endif

    </section>


    {{-- Existing Reminder Popup --}}

    @include('calling-crm.reminder-dialog')

</div>


<script>

document.addEventListener('DOMContentLoaded', function () {

    /*
    |--------------------------------------------------------------------------
    | Custom Date Fields
    |--------------------------------------------------------------------------
    */

    const dateRange = document.getElementById('cr-date-range');

    function toggleCustomDates() {

        const isCustom = dateRange?.value === 'custom';

        document.querySelectorAll('[data-custom-date]')
            .forEach(function (field) {

                field.hidden = !isCustom;

                const input = field.querySelector('input');

                if (input) {

                    input.required = isCustom;

                    input.disabled = !isCustom;
                }

            });

    }

    dateRange?.addEventListener(
        'change',
        toggleCustomDates
    );

    toggleCustomDates();


    /*
    |--------------------------------------------------------------------------
    | View History Toggle
    |--------------------------------------------------------------------------
    */

    document.querySelectorAll('[data-call-details]')
        .forEach(function (button) {

            button.addEventListener('click', function () {

                const rowId = button.dataset.callDetails;

                const row = document.getElementById(rowId);

                if (!row) {

                    return;
                }

                row.hidden = !row.hidden;

                button.setAttribute(
                    'aria-expanded',
                    String(!row.hidden)
                );

            });

        });


    /*
    |--------------------------------------------------------------------------
    | Inactive Employee Auto Refresh
    |--------------------------------------------------------------------------
    */

    const inactivePanel = document.getElementById(
        'calling-inactive-users'
    );

    if (inactivePanel) {

        const inactiveList = inactivePanel.querySelector(
            '.cr-inactive-list'
        );

        let loading = false;

        async function refreshInactiveUsers() {

            if (loading) {

                return;
            }

            loading = true;

            try {

                const response = await fetch(
                    inactivePanel.dataset.url,
                    {
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        credentials: 'same-origin',
                        cache: 'no-store'
                    }
                );

                if (!response.ok) {

                    return;
                }

                const data = await response.json();

                if (!Array.isArray(data.users)) {

                    return;
                }

                inactiveList.replaceChildren();

                data.users.forEach(function (user) {

                    const item = document.createElement('li');

                    item.className = 'cr-inactive-name';

                    item.textContent =
                        user.name + ' · ' + user.duration;

                    inactiveList.appendChild(item);

                });

                inactivePanel.hidden = data.users.length === 0;

            } catch (error) {

                console.error(
                    'Inactive users refresh failed',
                    error
                );

            } finally {

                loading = false;
            }

        }

        setInterval(
            refreshInactiveUsers,
            30000
        );

    }


    /*
    |--------------------------------------------------------------------------
    | Lucide Icons
    |--------------------------------------------------------------------------
    */

    if (window.lucide) {

        window.lucide.createIcons();

    }

});

</script>

@endsection