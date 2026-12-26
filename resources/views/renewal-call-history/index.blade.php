@extends('layouts.crm')
@section('title', 'Renewal Call History')
@section('content')
    @php
        $labels = [
            'not_answer' => 'Not Answered',
            'no_answer' => 'Not Answered',
            'not_answered' => 'Not Answered',
            'intrested' => 'Interested',
            'missed' => 'Missed Call',
        ];
        $label = fn ($s) => $labels[$s ?? ''] ?? ($s ? ucwords(str_replace('_',' ',$s)) : '—');
        $color = fn ($s) => in_array($s,['demo_sent','interested','intrested','answered','completed','converted']) ? 'green' : (in_array($s,['missed','not_interested','rejected']) ? 'red' : (in_array($s,['not_answered','not_answer','no_answer','busy']) ? 'amber' : 'gray'));
        $callTypeLabel = fn ($type) => match ($type) {
            'dial', 'dialed' => 'Dialed',
            'missed' => 'Missed',
            'crm' => 'CRM',
            default => $label($type),
        };
        $callTypeColor = fn ($type) => match ($type) {
            'dial', 'dialed' => 'blue',
            'incoming' => 'green',
            'missed', 'rejected' => 'red',
            default => 'gray',
        };
        $duration = fn ($s) => $s === null ? '—' : sprintf('%02d:%02d:%02d',intdiv(max(0,(int)$s),3600),intdiv(max(0,(int)$s)%3600,60),max(0,(int)$s)%60);
        $cards = [
            'demo_sent' => ['Demo Sent', 'green', 'send'],
            'total' => ['Total Calling', 'blue', 'phone'],
            'dialed' => ['Dialed Calls', 'blue', 'phone-outgoing'],
            'not_answered' => ['Not Answered', 'amber', 'phone-missed'],
            'not_interested' => ['Not Interested', 'red', 'ban'],
            'missed' => ['Missed Calls', 'red', 'phone-missed'],
            'interested' => ['Interested', 'green', 'thumbs-up'],
            'renewed' => ['Renewed', 'green', 'badge-check'],
        ];
        $ranges = [
            'all' => 'All Time',
            'today' => 'Today',
            'yesterday' => 'Yesterday',
            'last_7_days' => 'Last 7 Days',
            'last_30_days' => 'Last 30 Days',
            'custom' => 'Custom Date Range',
        ];

        $overviewSections = [];

        if ($showTodayOverview) {
            $overviewSections[] = [
                'title' => "Today's Calling Overview",
                'range' => 'today',
                'subtitle' => $today->format('d M Y, l'),
                'counts' => $todayOverview,
                'show_renewed' => false,
            ];
        }

        $rangeSubtitle = $ranges[$dateRange];

        if ($dateRange === 'custom') {
            $rangeSubtitle = \Carbon\CarbonImmutable::parse($filters['date_from'], $reportTimezone)->format('d M Y')
                . ' – '
                . \Carbon\CarbonImmutable::parse($filters['date_to'], $reportTimezone)->format('d M Y');
        } elseif ($dateRange === 'today') {
            $rangeSubtitle = $today->format('d M Y, l');
        } elseif ($dateRange === 'yesterday') {
            $rangeSubtitle = $today->subDay()->format('d M Y, l');
        }

        $overviewSections[] = [
            'title' => match ($dateRange) {
                'all' => 'Overall Calling Overview',
                'today' => "Today's Calling Overview",
                'yesterday' => "Yesterday's Calling Overview",
                default => 'Filtered Calling Overview',
            },
            'range' => $dateRange,
            'subtitle' => $rangeSubtitle,
            'counts' => $filteredOverview,
            'show_renewed' => $showRenewedCard,
        ];
    @endphp

    @include('partials.hot-lead-indicator-style')
    <style>
        .rch {
            display: grid;
            gap: 16px;
            color: #18233c;
        }

        .rch * {
            box-sizing: border-box;
        }

        .rch .rch-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }

        .rch .rch-title {
            font-size: 24px;
            font-weight: 750;
            margin: 0;
        }

        .rch .rch-subtitle {
            font-size: 13px;
            color: #64748b;
            margin: 4px 0 0;
        }

        .rch .rch-panel {
            border: 1px solid #e1e7ef;
            background: #fff;
            border-radius: 12px;
            overflow: hidden;
        }

        .rch .rch-panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            padding: 12px 16px;
            gap: 10px;
            border-bottom: 1px solid #e9eef5;
        }

        .rch .rch-panel-title {
            font-size: 15px;
            font-weight: 700;
            margin: 0;
        }

        .rch .rch-cards {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            padding: 12px;
        }

        .rch .rch-card {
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

        .rch .rch-card[href]:hover {
            border-color: #818cf8;
            transform: translateY(-2px);
        }

        .rch .rch-card-label {
            color: #64748b;
            font-size: 12px;
            font-weight: 600;
        }

        .rch .rch-count {
            display: block;
            font-size: 25px;
            line-height: 1.3;
            font-weight: 750;
            margin-top: 4px;
        }

        .rch .rch-card-icon {
            padding: 10px;
            border-radius: 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .rch .rch-green {
            color: #15803d;
            background: #dcfce7;
        }

        .rch .rch-blue {
            color: #1d4ed8;
            background: #dbeafe;
        }

        .rch .rch-amber {
            color: #92400e;
            background: #fef3c7;
        }

        .rch .rch-red {
            color: #b91c1c;
            background: #fee2e2;
        }

        .rch .rch-gray {
            color: #475569;
            background: #f1f5f9;
        }

        .rch .rch-filters {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            padding: 16px;
        }

        .rch .rch-field {
            display: flex;
            flex-direction: column;
            gap: 5px;
            min-width: 0;
        }

        .rch .rch-field label {
            font-size: 12px;
            font-weight: 650;
            color: #475569;
        }

        .rch .rch-input {
            width: 100%;
            border: 1px solid #dce3ec;
            border-radius: 7px;
            background: #fff;
            min-height: 36px;
            padding: 7px 10px;
            font-size: 13px;
            outline: none;
        }

        .rch .rch-input:focus {
            border-color: #6366f1;
            box-shadow: 0 0 0 2px #6366f120;
        }

        .rch .rch-filter-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            padding: 0 16px 16px;
        }

        .rch .rch-btn {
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

        .rch .rch-btn:hover {
            background: #f1f5f9;
        }

        .rch .rch-primary {
            background: #4f46e5;
            border-color: #4f46e5;
            color: #fff;
        }

        .rch .rch-primary:hover {
            background: #4338ca;
        }

        .rch .rch-icon {
            width: 15px;
            height: 15px;
        }

        .rch .rch-scroll {
            width: 100%;
            overflow-x: auto;
        }

        .rch .rch-table {
            width: 100%;
            min-width: 650px;
            border-collapse: collapse;
            text-align: left;
            font-size: 13px;
        }

        .rch .rch-table th {
            background: #f8fafc;
            font-size: 11px;
            font-weight: 750;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            color: #475569;
            padding: 12px 10px;
            white-space: nowrap;
        }

        .rch .rch-table td {
            border-bottom: 1px solid #edf1f6;
            padding: 12px 10px;
            vertical-align: middle;
        }

        .rch .rch-table tbody tr:hover {
            background: #f8fafc;
        }

        .rch .rch-name {
            font-weight: 650;
            color: #1e293b;
            display: block;
        }

        .rch .rch-muted {
            display: block;
            color: #64748b;
            font-size: 11px;
            margin-top: 3px;
        }

        .rch .rch-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 4px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 650;
            white-space: nowrap;
        }

        .rch .rch-pagination {
            padding: 14px;
        }

        .rch .rch-empty {
            text-align: center;
            padding: 40px !important;
            color: #64748b;
        }

        .rch .rch-inactive-users {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 7px;
            padding: 9px 14px;
            background: #fff7ed;
            border-bottom: 1px solid #fed7aa;
        }

        .rch .rch-inactive-users[hidden] {
            display: none;
        }

        .rch .rch-inactive-label {
            color: #9a3412;
            font-size: 12px;
        }

        .rch .rch-inactive-list {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            padding: 0;
            margin: 0;
            list-style: none;
        }

        .rch .rch-inactive-name {
            font-size: 11px;
            padding: 4px 7px;
            background: #ffedd5;
            color: #9a3412;
            border-radius: 5px;
        }

        .rch [hidden] {
            display: none !important;
        }

        .rch { gap: 8px; }

        .rch .rch-title { font-size: 20px; }

        .rch .rch-panel-header { padding: 7px 12px; gap: 5px; }

        .rch .rch-cards { grid-template-columns: repeat(5,minmax(0,1fr)); padding: 7px; gap: 7px; }

        .rch .rch-card { padding: 8px 10px; border-radius: 7px; }

        .rch .rch-count { font-size: 20px; margin-top: 1px; }

        .rch .rch-card-icon { padding: 5px; }

        .rch .rch-card-icon svg { width: 17px; height: 17px; }

        .rch .rch-filters { grid-template-columns: repeat(6,minmax(0,1fr)); padding: 8px 12px; gap: 7px; }

        .rch .rch-input { min-height: 30px; padding: 4px 7px; }

        .rch .rch-filter-actions { padding: 0 12px 8px; }

        .rch .rch-table { font-size: 12px; }
        .rch .rch-cell-tags { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; }
        .rch .rch-cell-tags + .rch-muted,
        .rch .rch-muted + .rch-cell-tags { margin-top: 4px; }
        .rch .rch-remark { min-width: 105px; max-width: 235px; white-space: pre-wrap; overflow-wrap: anywhere; }
        .rch .rch-table .rch-actions { max-width: 300px; gap: 4px; }

        .rch .rch-table th, .rch .rch-table td { padding: 6px 7px; }

        .rch .rch-muted { margin-top: 1px; }

        .rch .rch-btn { padding: 4px 7px; font-size: 11px; }

        .rch .rch-badge { padding: 2px 5px; }

        .rch .rch-pagination { padding: 8px; }

        .rch .rch-head,
        .rch .rch-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }

        .rch .rch-head {
            justify-content: space-between;
            padding: 12px 16px;
        }

        .rch .rch-btn:disabled {
            opacity: .55;
            cursor: default;
        }

        .rch-expanded>td {
            background: #f1f5f9;
            padding: 12px;
        }

        .rch-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit,minmax(230px,1fr));
            gap: 8px;
        }

        .rch-item {
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 10px;
            overflow-wrap: anywhere;
            white-space: normal;
        }

        .rch-item audio {
            width: 100%;
            height: 36px;
            margin-top: 6px;
        }

        .rch-dialog {
            border: 0;
            border-radius: 14px;
            padding: 0;
            width: min(92vw,680px);
            max-height: 90vh;
            color: #1e293b;
            box-shadow: 0 16px 60px #0004;
        }

        .rch-dialog::backdrop {
            background: #0f172a88;
        }

        .rch-dialog-body {
            padding: 16px;
            display: grid;
            gap: 10px;
        }

        .rch-package-summary {
            max-height: 220px;
            overflow: auto;
        }

        .rch-error {
            color: #b91c1c;
            font-size: 12px;
        }

        @media (max-width: 1000px) {
            .rch .rch-cards,
            .rch .rch-filters {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 540px) {
            .rch .rch-cards,
            .rch .rch-filters {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        /* Freeze the real table header while preserving horizontal scrolling. */
        .rch .rch-scroll > .rch-table > thead {
            position: relative;
            z-index: 5;
            transform: translateY(var(--history-header-offset, 0px));
        }

        .rch .rch-scroll > .rch-table > thead > tr > th {
            background: #f8fafc;
            box-shadow: inset 0 -1px 0 #e1e7ef;
        }

    </style>

    <div class="rch">
        <header class="rch-header">
            <div>
                <h1 class="rch-title">
                    Renewal Call History
                </h1>
                <p class="rch-subtitle">Renewal customer calls and package details.</p>
            </div>
            <div class="rch-actions">
                <a class="rch-btn" href="{{ route('renewal-leads.index') }}">
                    Renewal Leads
                </a>
                <a class="rch-btn" href="{{ route('renewal-call-history.index') }}">
                    <i data-lucide="refresh-cw" class="rch-icon" aria-hidden="true"></i>
                    Refresh
                </a>
            </div>
        </header>
        @if(session('renewal_mark_success'))
            <p class="rch-badge rch-green" role="status">
                {{ session('renewal_mark_success') }}
            </p>
        @endif
        @foreach($overviewSections as $section)
            <section class="rch-panel">
                <div class="rch-panel-header">
                    <h2 class="rch-panel-title">{{ $section['title'] }}</h2>
                    <span class="rch-subtitle">
                        {{ $section['subtitle'] }}
                    </span>
                </div>
                <div class="rch-cards">
                    @foreach($cards as $key => [$name, $cardColor, $icon])
                    @continue($key === 'renewed' && !$section['show_renewed'])
                        @php
                            $params = array_merge($cardFilters, ['date_range' => $section['range']]);

                            if ($section['range'] !== 'custom') {
                                unset($params['date_from'], $params['date_to']);
                            }

                            $currentType = $params['call_type'] ?? '';

                            if ($key === 'missed') {
                                // An existing non-missed type can overlap only through missed status.
                                if ($currentType !== '' && $currentType !== 'missed') {
                                    $params['status'] = 'missed';
                                } else {
                                    $params['call_type'] = 'missed';
                                }
                            } elseif ($key === 'dialed') {
                                // Dialed records in the missed filter must have missed status.
                                if ($currentType === 'missed') {
                                    $params['status'] = 'missed';
                                }
                                $params['call_type'] = 'dialed';
                            } elseif (!in_array($key, ['total', 'renewed'], true)) {
                                $params['status'] = $key;
                            }

                            $cardCount = $section['counts'][$key] ?? 0;
                            $cardUrl = $key === 'renewed'
                                ? route('renewal-call-history.renewed', array_merge($params, ['from_call_history' => 1]))
                                : route('renewal-call-history.index', $params) . '#renewal-call-list';
                        @endphp

                        <a class="rch-card"
                            @if($cardCount > 0 || in_array($key, ['total', 'renewed'], true))
                                href="{{ $cardUrl }}"
                            @else
                                aria-disabled="true"
                            @endif>
                            <div>
                                <span class="rch-card-label">
                                    {{ $section['range'] === 'today' ? 'Today' : 'Total' }} {{ $name }}
                                    @if($key === 'renewed' && $section['range'] !== 'all')
                                        (by call date)
                                    @endif
                                </span>
                                <strong class="rch-count">
                                    {{ number_format($cardCount) }}
                                </strong>
                            </div>
                            <span class="rch-card-icon rch-{{ $cardColor }}">
                                <i data-lucide="{{ $icon }}" aria-hidden="true"></i>
                            </span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endforeach
        <section class="rch-panel">
            <div class="rch-panel-header">
                <h2 class="rch-panel-title">Filter Renewal Call History</h2>
            </div>
            <form method="GET" action="{{ route('renewal-call-history.index') }}">
                @if(!empty($filters['renewal_lead_id']))
                    <input type="hidden" name="renewal_lead_id" value="{{ $filters['renewal_lead_id'] }}">
                @endif

                <div class="rch-filters">
                    <div class="rch-field">
                        <label for="rch-no-leads">Lead Link</label>
                        <select id="rch-no-leads" name="no_leads" class="rch-input">
                            <option value="">All Calls</option>
                            <option value="1" @selected(!empty($filters['no_leads']))>No Leads</option>
                        </select>
                    </div>
                    <div class="rch-field">
                        <label for="rch-hot-only">Lead Type</label>
                        <select id="rch-hot-only" name="hot_only" class="rch-input">
                            <option value="">All Leads</option>
                            <option value="1" @selected(!empty($filters['hot_only']))>Hot Leads Only</option>
                        </select>
                    </div>
                    <div class="rch-field">
                        <label>
                            Search Customer
                        </label>
                        <input class="rch-input" name="search" value="{{ $search }}" placeholder="Name, mobile, lead ID">
                    </div>
                    @if($canFilterEmployees)
                        <div class="rch-field">
                            <label>
                                Employee
                            </label>
                            <select class="rch-input" name="user_id">
                                <option value="">
                                    All Employees
                                </option>
                                @foreach($users as $employee)
                                    <option value="{{ $employee->id }}" @selected((string)$selectedUserId===(string)$employee->id)>
                                        {{ $employee->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div class="rch-field">
                        <label>
                            Call Status
                        </label>
                        <select class="rch-input" name="status">
                            <option value="">
                                All Statuses
                            </option>
                            @foreach($statuses as $status)
                                <option value="{{ $status }}" @selected($selectedStatus===$status)>
                                    {{ $label($status) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="rch-field">
                        <label>
                            Customer Status
                        </label>
                        <select class="rch-input" name="customer_status">
                            <option value="">
                                All Customers
                            </option>
                            @foreach(['active'=>'Active','inactive'=>'Inactive'] as $v=>$t)
                                <option value="{{ $v }}" @selected($customerStatus===$v)>
                                    {{ $t }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="rch-field">
                        <label>
                            Package Expiry
                        </label>
                        <select class="rch-input" name="package">
                            <option value="">
                                All Packages
                            </option>
                            @foreach(['expiring_soon'=>'Expiring in 30 Days','expired_two_months'=>'Expired Before 2 Months'] as $v=>$t)
                                <option value="{{ $v }}" @selected($packageFilter===$v)>
                                    {{ $t }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="rch-field">
                        <label>
                            Date Range
                        </label>
                        <select class="rch-input" name="date_range" id="rch-date-range">
                            @foreach($ranges as $v=>$t)
                                <option value="{{ $v }}" @selected($dateRange===$v)>
                                    {{ $t }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    @foreach(['date_from'=>'From Date','date_to'=>'To Date'] as $v=>$t)
                        <div class="rch-field" data-rch-custom-date @if($dateRange!=='custom') hidden @endif>
                            <label>
                                {{ $t }}
                            </label>
                            <input class="rch-input" type="date" name="{{ $v }}" value="{{ $filters[$v]??'' }}">
                        </div>
                    @endforeach
                    <div class="rch-field">
                        <label>
                            Direction
                        </label>
                        <select class="rch-input" name="direction">
                            <option value="">
                                All Directions
                            </option>
                            @foreach(['incoming','outgoing'] as $v)
                                <option value="{{ $v }}" @selected(request('direction')===$v)>
                                    {{ ucfirst($v) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="rch-field">
                        <label>
                            Call Type
                        </label>
                        <select class="rch-input" name="call_type">
                            <option value="">
                                All Call Types
                            </option>
                            @foreach(['incoming', 'outgoing', 'dialed', 'missed', 'rejected'] as $type)
                                <option value="{{ $type }}" @selected(
                                    $type === request('call_type')
                                    || ($type === 'dialed' && request('call_type') === 'dial')
                                )>
                                    {{ $callTypeLabel($type) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="rch-field">
                        <label>
                            Records Per Page
                        </label>
                        <input class="rch-input" type="number" name="per_page" min="1" max="500" value="{{ $perPage }}">
                    </div>
                </div>
                <div class="rch-filter-actions">
                    <button class="rch-btn rch-primary" type="submit">
                        <i data-lucide="filter" class="rch-icon" aria-hidden="true"></i>
                        Apply Filters
                    </button>
                    <a class="rch-btn" href="{{ route('renewal-call-history.index') }}">Reset</a>
                </div>
            </form>
        </section>
        <section class="rch-panel" id="renewal-call-list">
            <div class="rch-panel-header">
                <div>
                    <h2 class="rch-panel-title">All Renewal Call History</h2>
                    <div class="rch-subtitle">
                        Showing {{ $histories->firstItem()??0 }} – {{ $histories->lastItem()??0 }} of {{ number_format($histories->total()) }} calls
                    </div>
                </div>
                <span class="rch-badge rch-blue">
                    <i data-lucide="history" class="rch-icon" aria-hidden="true"></i>
                    Latest Calls First
                </span>
            </div>
            @if($canFilterEmployees)
                @php
                    $activityParams = ['activity_only' => 1];
                    if ($selectedUserId !== null) {
                        $activityParams['user_id'] = $selectedUserId;
                    }
                @endphp
                <div class="rch-inactive-users"
                    data-rch-activity-url="{{ route('renewal-call-history.index', $activityParams) }}"
                    @if(empty($inactiveCallers)) hidden @endif>
                    <strong class="rch-inactive-label">No call logged in last 10 min</strong>
                    <ul class="rch-inactive-list">
                        @foreach($inactiveCallers as $caller)
                            <li class="rch-inactive-name">{{ $caller['name'] }} · {{ $caller['duration'] }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <div class="rch-scroll">
                <table class="rch-table">
                    <thead>
                        <tr>
                            <th scope="col">Customer</th>
                            <th scope="col">Call</th>
                            <th scope="col">Timing</th>
                            <th scope="col">Reminder Remark</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($histories as $call)
                            @php
                                $lead=$call->renewalLead;

                                $actor = auth()->user();

                                $canManageTenantRenewals = $actor->hasAnyRole([
                                    'super_admin', 'owner', 'admin',
                                ]);

                                $mobileForCall = $call->mobileCallNumberFor($actor);

                                $canUseRenewalMark = $lead
                                    && !$lead->source_archived_at
                                    && $actor->is_active;

                                $canMarkRenewed = $canUseRenewalMark
                                    && !$lead->is_renewed
                                    && $actor->can('leads.update')
                                    && $actor->canWorkOnLeads('renewal')
                                    && ($canManageTenantRenewals || (int) $lead->assigned_to === (int) $actor->id);

                                $packages=$lead?->packages??collect();
                                $name = $lead ? ($lead->business_name ?: ($lead->name ?: 'Unnamed Lead')) : 'No Leads';
                                $location = trim(($lead?->city ?? '') . ' ' . ($lead?->state ?? ''));
                                $currentCallType = $call->call_type ?: ($call->direction ?: 'crm');
                                $mobile=$call->mobile?:$lead?->phone;
                                $callDate=($call->call_at??$call->created_at)?->copy()->setTimezone($reportTimezone);
                                $actual=$call->call_type==='missed'?'missed':$call->call_status;
                                $showCallType = !in_array($currentCallType, ['outgoing', 'crm'], true);
                                $showCallStatus = $actual && $actual !== 'outgoing' && (
                                    !$showCallType || $callTypeLabel($actual) !== $callTypeLabel($currentCallType)
                                );
                                $customerState=match((string)$lead?->customer_status){
                                    '1',
                                    'active'=>'Active',
                                    '0',
                                    'inactive'=>'Inactive',
                                    'new'=>'New',
                                    default=>'Unknown'
                                };
                                $canRemind=$lead && !$lead->source_archived_at && auth()->user()->is_active && (auth()->user()->hasRole('super_admin') || ((int)$lead->assigned_to===(int)auth()->id() && (int)$lead->company_id===(int)auth()->user()->company_id));
                            @endphp

                            <tr>
                                <td>
                                    <span class="rch-name">
                                        {{ $name }}
                                        @if($lead?->local_deleted_at)
                                            <span class="rch-badge rch-red">Deleted Lead</span>
                                        @endif
                                        @if($lead?->is_hot)
                                            <span class="hot-lead-dot" role="img" aria-label="Hot Lead" title="Hot Lead"></span>
                                        @endif
                                    </span>
                                    <span class="rch-muted">{{ $mobile ?: '—' }}@if($location) · {{ $location }}@endif</span>

                                    @if($lead)
                                        <div class="rch-cell-tags">
                                            <span class="rch-badge rch-{{ $customerState === 'Active' ? 'green' : ($customerState === 'Inactive' ? 'red' : 'gray') }}">
                                                {{ $customerState }}
                                            </span>
                                            <span class="rch-muted">{{ $packages->count() }} {{ \Illuminate\Support\Str::plural('package', $packages->count()) }}</span>
                                        </div>
                                    @endif
                                </td>
                                <td>
                                    <div class="rch-cell-tags">
                                        @if($showCallType)
                                            <span class="rch-badge rch-{{ $callTypeColor($currentCallType) }}">
                                                {{ $callTypeLabel($currentCallType) }}
                                            </span>
                                        @endif
                                        @if($showCallStatus)
                                            <span class="rch-badge rch-{{ $color($actual) }}">{{ $label($actual) }}</span>
                                        @elseif(!$showCallType)
                                            <span class="rch-muted">—</span>
                                        @endif
                                    </div>
                                    <span class="rch-muted">{{ $call->user?->name ?? 'Unknown User' }}</span>
                                    @if($mobileForCall !== null)
                                        <div style="margin-top: 6px;">
                                            <button type="button"
                                                class="rch-btn rch-primary"
                                                title="Call {{ $mobileForCall }} on your registered mobile"
                                                data-rch-call-url="{{ route('renewal-call-history.call-on-mobile', ['history' => $call->id]) }}">
                                                Call
                                            </button>

                                            <span class="rch-muted"
                                                data-rch-call-feedback
                                                role="status"></span>
                                        </div>
                                    @endif
                                </td>
                                <td>
                                    <span class="rch-name">{{ $callDate?->format('d M Y') ?? '—' }}</span>
                                    <span class="rch-muted">{{ $callDate?->format('h:i:s A') ?? '—' }}</span>
                                    <span class="rch-muted">
                                        {{ $duration($call->call_duration) }} · {{ $lead?->call_histories_count ?? 1 }}
                                        {{ \Illuminate\Support\Str::plural('call', $lead?->call_histories_count ?? 1) }}
                                    </span>
                                </td>
                                <td>
                                    <div class="rch-remark" data-reminder-remark="{{ $call->renewal_lead_id }}">{{ $call->latest_reminder_remark ?? '—' }}</div>
                                </td>
                                <td>
                                    <div class="rch-actions">
                                        
                                        <button type="button" class="rch-btn" data-rch-toggle="history" data-id="{{ $call->id }}" data-url="{{ route('renewal-call-history.history',['history'=>$call->id]) }}" aria-expanded="false">
                                            View History
                                        </button>
                                        @if($lead)
                                            <button type="button" class="rch-btn" data-rch-toggle="packages" data-id="{{ $call->id }}" aria-expanded="false">
                                                View Packages
                                            </button>
                                        @endif
                                        @if($lead && $lead->canBeDeletedBy($actor))
                                            <form method="POST"
                                                action="{{ route('renewal-leads.delete') }}"
                                                onsubmit="return confirm('Delete this renewal lead from the active list? Its call history will be retained.');">
                                                @csrf
                                                <input type="hidden" name="lead_ids[]" value="{{ $lead->id }}">
                                                <button type="submit" class="rch-btn"
                                                    style="background:#fee2e2;color:#b91c1c;border-color:#fecaca;">
                                                    Delete Lead
                                                </button>
                                            </form>
                                        @endif
                                        @if($canMarkRenewed)
                                            <form method="POST"
                                                action="{{ route('renewal-call-history.renew.mark', ['renewalLead' => $lead->id]) }}"
                                                onsubmit="return confirm('Mark this lead as renewed?')">

                                                @csrf
                                                @method('PATCH')

                                                <button type="submit" class="rch-btn">
                                                    Mark as Renew
                                                </button>
                                            </form>
                                        @endif
                                        @if($canRemind && auth()->user()->can('leads.update'))
                                            <form method="POST" action="{{ route('renewal-call-history.hot.update', ['renewalLead' => $lead->id]) }}">
                                                @csrf
                                                @method('PATCH')

                                                <input type="hidden" name="is_hot" value="{{ $lead->is_hot ? 0 : 1 }}">

                                                <button type="submit" class="rch-btn">
                                                    {{ $lead->is_hot ? 'Unmark Hot' : 'Mark Hot' }}
                                                </button>
                                            </form>
                                        @endif
                                        @if($canRemind)
                                            <button type="button" class="rch-btn rch-primary" data-rch-remind data-id="{{ $call->id }}" data-name="{{ $name }}" data-mobile="{{ $mobile }}" data-url="{{ route('renewal-web-reminders.store',['renewalLead'=>$lead->id]) }}">
                                                Set Reminder
                                            </button>
                                        @endif
                                        @if($call->recording)
                                            <a class="rch-btn" href="{{ route('renewal-call-history.recording',['history'=>$call->id]) }}" target="_blank" rel="noopener">
                                                Recording
                                            </a>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                            <tr id="rch-history-{{ $call->id }}" class="rch-expanded" hidden>
                                <td colspan="5">
                                    <div class="rch-head">
                                        <strong>
                                            Call History — {{ $name }}
                                        </strong>
                                    </div>
                                    <div class="rch-grid" data-rch-history-content>
                                    </div>
                                </td>
                            </tr>
                            <tr id="rch-packages-{{ $call->id }}" class="rch-expanded" hidden>
                                <td colspan="5">
                                    <div class="rch-head">
                                        <strong>
                                            All Packages — {{ $name }} ({{ $packages->count() }})
                                        </strong>
                                    </div>
                                    <div class="rch-grid" data-rch-package-content>
                                        @forelse($packages as $package)
                                            @php
                                                $start=$package->start_date?->toDateString();
                                                $expiry=$package->expiry_date?->toDateString();
                                                $todayDate=$today->toDateString();
                                                $ps=match(true){
                                                    $expiry!==null&&$expiry<$todayDate=>'Expired',
                                                    (string)$package->package_status!=='1'=>'Inactive',
                                                    $start!==null&&$start>$todayDate=>'Upcoming',
                                                    $start===null||$expiry===null=>'Unknown',
                                                    $expiry<=$today->addDays(30)->toDateString()=>'Expiring Soon',
                                                    default=>'Active'
                                                };
                                                $pc=match($ps){
                                                    'Active'=>'green',
                                                    'Expired',
                                                    'Inactive'=>'red',
                                                    'Expiring Soon'=>'amber',
                                                    'Upcoming'=>'blue',
                                                    default=>'gray'
                                                };
                                            @endphp

                                            <div class="rch-item">
                                                <div class="rch-head" style="padding:0">
                                                    <strong>
                                                        {{ $package->package_name?:'Package' }}
                                                    </strong>
                                                    <span class="rch-badge rch-{{ $pc }}">
                                                        {{ $ps }}
                                                    </span>
                                                </div>
                                                <div class="rch-muted">
                                                    Start: {{ $package->start_date?->format('d M Y')??'—' }}
                                                </div>
                                                <div>
                                                    Expiry:
                                                    <strong>
                                                        {{ $package->expiry_date?->format('d M Y')??'—' }}
                                                    </strong>
                                                </div>
                                                <div>
                                                    Price: {{ $package->package_price!==null?'₹'.number_format((float)$package->package_price,2):'—' }}
                                                </div>
                                                <div>
                                                    Selling Price: {{ $package->selling_price!==null?'₹'.number_format((float)$package->selling_price,2):'—' }}
                                                </div>
                                                @if($package->package_description)
                                                    <div class="rch-muted">
                                                        {{ $package->package_description }}
                                                    </div>
                                                @endif
                                            </div>
                                        @empty
                                            <div class="rch-muted">
                                                No packages available.
                                            </div>
                                        @endforelse
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="rch-empty">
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
        </section>
        <dialog id="rch-set-dialog" class="rch-dialog">
            <form id="rch-set-form" class="rch-dialog-body">
                <div class="rch-head" style="padding:0">
                    <strong class="rch-title">
                        Set Renewal Reminder
                    </strong>
                    <button type="button" class="rch-btn" id="rch-set-close" aria-label="Close">
                        ×
                    </button>
                </div>
                <div>
                    <strong id="rch-set-name">
                    </strong>
                    <div class="rch-muted" id="rch-set-mobile">
                    </div>
                </div>
                <div class="rch-package-summary rch-grid" id="rch-set-packages">
                </div>
                <div class="rch-field">
                    <label for="rch-remind-at">
                        Reminder Date &amp; Time (IST, optional)
                    </label>
                    <input id="rch-remind-at" class="rch-input" type="datetime-local" name="remind_at">
                </div>
                <div class="rch-field">
                    <label for="rch-message">
                        Reminder Message
                    </label>
                    <textarea id="rch-message" class="rch-input" name="message" maxlength="500" rows="3" required></textarea>
                </div>
                <div id="rch-set-error" class="rch-error" role="alert">
                </div>
                <button class="rch-btn rch-primary" type="submit">
                    Save Reminder
                </button>
            </form>
        </dialog>
    </div>
    <script>
        (() => {
            const root = document.querySelector(".rch");
            if (!root)
                return;


            const callButtons = root.querySelectorAll("[data-rch-call-url]");
            let callPending = false;

            callButtons.forEach(button => {
                button.addEventListener("click", async () => {
                    if (callPending) return;

                    const feedback = button.parentElement.querySelector("[data-rch-call-feedback]");
                    callPending = true;
                    callButtons.forEach(item => { item.disabled = true; });
                    feedback.textContent = "";
                    button.textContent = "Sending…";

                    try {
                        const response = await fetch(button.dataset.rchCallUrl, {
                            method: "POST",
                            credentials: "same-origin",
                            headers: {
                                Accept: "application/json",
                                "X-CSRF-TOKEN": @json(csrf_token())
                            }
                        });
                        const result = await response.json().catch(() => ({}));

                        if (!response.ok || result.status !== true) {
                            throw new Error(result.message || "Call request failed (HTTP " + response.status + ").");
                        }

                        feedback.textContent = result.message;
                    } catch (error) {
                        feedback.textContent = error.message || "Unable to send call request.";
                    } finally {
                        button.textContent = "Call";
                        setTimeout(() => {
                            callPending = false;
                            callButtons.forEach(item => { item.disabled = false; });
                        }, 2000);
                    }
                });
            });
            const dateRange = document.getElementById("rch-date-range");
            function dates() {
                root.querySelectorAll("[data-rch-custom-date]").forEach(el => {
                    const on = dateRange.value === "custom";
                    el.hidden = !on;
                    el.querySelector("input").disabled = !on;
                    el.querySelector("input").required = on;
                });
            }
            dateRange.addEventListener("change", dates);
            dates();
            const fmt = s => {
                s = Math.max(0, Math.floor(Number(s) || 0));
                return [Math.floor(s / 3600), Math.floor(s % 3600 / 60), s % 60].map(n => String(n).padStart(2, "0")).join(":");
            };
            function node(tag, txt, cls) {
                const el = document.createElement(tag);
                if (cls)
                    el.className = cls;
                if (txt !== undefined)
                    el.textContent = txt;
                return el;
            }
            const activityPanel = root.querySelector("[data-rch-activity-url]");
            if (activityPanel) {
                const list = activityPanel.querySelector(".rch-inactive-list");

                async function refreshInactiveCallers() {
                    try {
                        const response = await fetch(activityPanel.dataset.rchActivityUrl, {
                            credentials: "same-origin",
                            cache: "no-store",
                            headers: {
                                Accept: "application/json",
                                "X-Requested-With": "XMLHttpRequest"
                            }
                        });

                        if (!response.ok)
                            return;

                        const { users } = await response.json();
                        if (!Array.isArray(users))
                            return;

                        list.replaceChildren(...users.map(user =>
                            node("li", user.name + " · " + user.duration, "rch-inactive-name")
                        ));
                        activityPanel.hidden = users.length === 0;
                    } catch (error) {
                        console.error("Renewal call activity refresh failed", error);
                    } finally {
                        window.setTimeout(refreshInactiveCallers, 30000);
                    }
                }

                window.setTimeout(refreshInactiveCallers, 30000);
            }

            async function history(url, content, append = false) {
                const id = String(Number(content.dataset.requestId || 0) + 1);
                content.dataset.requestId = id;
                if (!append)
                    content.textContent = "Loading history...";
                try {
                    const res = await fetch(url, {
                        credentials: "same-origin",
                        headers: {
                            Accept: "application/json",
                            "X-Requested-With": "XMLHttpRequest"
                        }
                    });
                    if (!res.ok)
                        throw new Error("Unable to load history (" + res.status + ").");
                    const json = await res.json();
                    if (content.dataset.requestId !== id)
                        return;
                    if (!append)
                        content.replaceChildren();
                    content.querySelector("[data-rch-more]")?.remove();
                    if (!json.data?.length && !append) {
                        content.textContent = "No call history available.";
                        return;
                    }
                    for (const call of json.data || []) {
                        const item = node("div", undefined, "rch-item");
                        item.append(node("strong", call.employee || "Unknown User"));
                        const status = call.call_type === "missed" ? "MISSED CALL" : String(call.call_status || "\u2014").replaceAll("_", " ").toUpperCase();
                        if (status !== "OUTGOING") {
                            item.append(node("div", status, "rch-badge " + (["INTERESTED", "DEMO SENT", "COMPLETED", "ANSWERED", "CONVERTED"].includes(status) ? "rch-green" : (["MISSED CALL", "NOT INTERESTED", "REJECTED"].includes(status) ? "rch-red" : "rch-amber"))));
                        }
                        const type = call.call_type || call.direction;
                        if (type && !["outgoing", "crm"].includes(type)) {
                            const isDialed = type === "dial" || type === "dialed";
                            const tag = isDialed ? "Dialed"
                                : type.charAt(0).toUpperCase() + type.slice(1);
                            const tagColor = isDialed ? "rch-blue"
                                : type === "incoming" ? "rch-green"
                                : ["missed", "rejected"].includes(type) ? "rch-red" : "rch-gray";
                            const alreadyShown = tag.toUpperCase() === status
                                || (isDialed && status === "DIAL")
                                || (type === "missed" && status === "MISSED CALL");
                            if (!alreadyShown)
                                item.append(node("span", tag, "rch-badge " + tagColor));
                        }
                        item.append(node("div", [call.date || "\u2014", call.mobile || "\u2014", "Duration: " + fmt(call.duration)].join(" | "), "rch-muted"));
                        if (call.remarks)
                            item.append(node("div", "Remarks: " + call.remarks));
                        if (call.recording_url) {
                            const audio = node("audio");
                            audio.controls = true;
                            audio.preload = "none";
                            audio.src = call.recording_url;
                            audio.addEventListener("play", () => document.querySelectorAll("audio").forEach(a => {
                                if (a !== audio)
                                    a.pause();
                            }));
                            item.append(audio);
                        }
                        else
                            item.append(node("div", "No recording available", "rch-muted"));
                        content.append(item);
                    }
                    if (json.next_page_url) {
                        const more = node("button", "Load Older Calls", "rch-btn");
                        more.type = "button";
                        more.dataset.rchMore = "1";
                        more.onclick = async () => {
                            more.disabled = true;
                            try {
                                await history(json.next_page_url, content, true);
                            }
                            finally {
                                more.disabled = false;
                            }
                        };
                        content.append(more);
                    }
                }
                catch (e) {
                    if (content.dataset.requestId !== id)
                        return;
                    if (!append)
                        content.textContent = e.message;
                    else
                        content.append(node("div", e.message, "rch-error"));
                }
            }
            root.querySelectorAll("[data-rch-toggle]").forEach(btn => btn.addEventListener("click", () => {
                const type = btn.dataset.rchToggle;
                const row = document.getElementById("rch-" + type + "-" + btn.dataset.id);
                const open = row.hidden;
                row.hidden = !open;
                btn.setAttribute("aria-expanded", String(open));
                btn.textContent = (open ? "Hide " : "View ") + (type === "history" ? "History" : "Packages");
                if (type === "history") {
                    const content = row.querySelector("[data-rch-history-content]");
                    if (open)
                        history(btn.dataset.url, content);
                    else {
                        content.dataset.requestId = String(Number(content.dataset.requestId || 0) + 1);
                        content.querySelectorAll("audio").forEach(a => a.pause());
                    }
                }
            }));
            const dialog = document.getElementById("rch-set-dialog"), form = document.getElementById("rch-set-form"), error = document.getElementById("rch-set-error");
            let url = "";
            let saving = false;
            root.querySelectorAll("[data-rch-remind]").forEach(btn => btn.addEventListener("click", () => {
                if (saving)
                    return;
                form.reset();
                error.textContent = "";
                url = btn.dataset.url;
                document.getElementById("rch-set-name").textContent = btn.dataset.name;
                document.getElementById("rch-set-mobile").textContent = btn.dataset.mobile || "\u2014";
                const target = document.getElementById("rch-set-packages");
                const source = document.getElementById("rch-packages-" + btn.dataset.id)?.querySelector("[data-rch-package-content]");
                target.replaceChildren(...Array.from(source?.children || []).map(el => el.cloneNode(true)));
                dialog.showModal();
            }));
            document.getElementById("rch-set-close").onclick = () => {
                if (!saving)
                    dialog.close();
            };
            dialog.addEventListener("cancel", e => {
                if (saving)
                    e.preventDefault();
            });
            form.addEventListener("submit", async (e) => {
                e.preventDefault();
                if (saving || !url)
                    return;
                const submit = form.querySelector("[type=submit]");
                saving = true;
                submit.disabled = true;
                error.textContent = "";
                try {
                    const res = await fetch(url, {
                        method: "POST",
                        credentials: "same-origin",
                        headers: {
                            Accept: "application/json",
                            "Content-Type": "application/json",
                            "X-CSRF-TOKEN": @json(csrf_token()),
                            "X-Requested-With": "XMLHttpRequest"
                        },
                        body: JSON.stringify({
                            remind_at: form.elements.remind_at.value || null,
                            message: form.elements.message.value.trim()
                        })
                    });
                    const json = await res.json().catch(() => ({}));
                    if (!res.ok || !json.success)
                        throw new Error(Object.values(json.errors || {}).flat().join(" ") || json.message || "Unable to save reminder (" + res.status + ").");
                    dialog.close();

                    const saved = json.data;

                    root.querySelectorAll('[data-reminder-remark]').forEach(cell => {
                        if (cell.dataset.reminderRemark === String(saved.renewal_lead_id)) {
                            cell.textContent = saved.message;
                        }
                    });
                    const notice = node("div", json.message || "Reminder saved.", "rch-badge rch-green");
                    notice.setAttribute("role", "status");
                    root.prepend(notice);
                    setTimeout(() => notice.remove(), 5000);
                }
                catch (e) {
                    error.textContent = e.message;
                }
                finally {
                    saving = false;
                    submit.disabled = false;
                }
            });
        })();
    </script>



<script>
(() => {
    const init = () => {
        const table = document.querySelector('.rch .rch-scroll > .rch-table');
        const head = table?.tHead;
        if (!table || !head) return;

        const topbar = document.querySelector('#crmMain > header');
        const report = table.closest('.rch');
        let pending = false;
        let lastOffset = null;

        const update = () => {
            pending = false;

            // The CRM header already stays at top:0; pin just below it.
            const top = topbar
                ? Math.max(0, topbar.getBoundingClientRect().bottom)
                : 0;
            const rect = table.getBoundingClientRect();
            const headHeight = head.getBoundingClientRect().height;

            // Keep the header in its own table and let it leave with the last row.
            const maxOffset = Math.max(0, rect.height - headHeight);
            const offset = Math.max(0, Math.min(top - rect.top, maxOffset));

            if (offset !== lastOffset) {
                head.style.setProperty('--history-header-offset', offset + 'px');
                lastOffset = offset;
            }
        };

        const schedule = () => {
            if (pending) return;
            pending = true;
            window.requestAnimationFrame(update);
        };

        // Capture page and container scroll events (including horizontal scroll).
        window.addEventListener('scroll', schedule, { passive: true, capture: true });
        window.addEventListener('resize', schedule, { passive: true });
        window.addEventListener('load', schedule, { once: true });

        // Recalculate after expanded call histories, refreshes or sidebar resizing.
        if (typeof ResizeObserver !== 'undefined') {
            const observer = new ResizeObserver(schedule);
            observer.observe(table);
            observer.observe(head);
            if (report) observer.observe(report);
            if (topbar) observer.observe(topbar);
        }

        schedule();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();
</script>

@endsection
