@extends('layouts.crm')

@section('title', $title)

@section('content')

@php

    // Load current assignees in one batch for the paginated lead history.
    if (!$withoutLead) {
        $histories->getCollection()->loadMissing('lead.assignedUser:id,name');
    }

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
        'not_interested_after_demo' => 'Not Interested After Demo',
        'manual_status' => 'Manual Status Update',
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
            'label' => 'Calls',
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

    if (!$withoutLead) {
        array_splice($overviewCards, 1, 0, [[
            'key' => 'not_interested_after_demo',
            'label' => 'Not Interested After Demo',
            'status' => 'not_interested_after_demo',
            'color' => 'red',
            'icon' => 'ban',
        ]]);
    }

    $overviewCards[] = ['key' => 'missed', 'label' => 'Missed Calls', 'status' => null, 'color' => 'red', 'icon' => 'phone-missed'];

    $salesCard = [
        'key' => 'sales',
        'label' => 'Sales',
        'status' => null,
        'color' => 'green',
        'icon' => 'badge-check',
    ];

    $overviewSections = [];

    if ($showTodayOverview) {
        $overviewSections[] = [
            'title' => "Today's Calling Overview",
            'range' => 'today',
            'subtitle' => $today->format('d M Y, l'),
            'counts' => $todayOverview,
            'show_sales' => false,
        ];
    }

    $rangeSubtitle = $dateRanges[$dateRange];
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
        'show_sales' => $showSalesCard,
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
    .hot-lead-dot {
        display: inline-block;
        width: 9px;
        height: 9px;
        margin-inline-start: 6px;
        vertical-align: middle;
        border: 1px solid #a16207;
        border-radius: 50%;
        background: #facc15;
        animation: calling-crm-hot-blink 1.4s ease-in-out infinite;
    }

    @keyframes calling-crm-hot-blink {
        0%, 100% { opacity: 1; }
        50% { opacity: 0.25; }
    }

    @media (prefers-reduced-motion: reduce) {
        .hot-lead-dot { animation: none; }
    }

    .cr-history-delete-toolbar {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        padding: 8px 12px;
    }

    .cr-history-delete-toolbar button {
        border-color: #b91c1c;
        color: #b91c1c;
    }

    .cr-history-delete-toolbar button:disabled {
        opacity: .55;
        cursor: default;
    }

    .cr-history-select {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        margin-inline-end: 4px;
    }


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

    .calling-report .cr-header-actions {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }

    .calling-report .cr-lead-dialog {
        width: min(92vw, 510px);
        border: 1px solid #e1e7ef;
        border-radius: 12px;
        margin: auto;
        padding: 0;
        max-height: 90vh;
        overflow-y: auto;
        background: #fff;
        color: #18233c;
    }

    .calling-report .cr-lead-details dt {
        font-size: 12px;
        color: #475569;
    }

    .calling-report .cr-lead-details dd {
        margin: 2px 0 0;
        font-weight: 650;
        overflow-wrap: anywhere;
    }

    .calling-report .cr-lead-dialog::backdrop {
        background: #0f172a80;
    }

    .calling-report .cr-lead-form {
        display: grid;
        gap: 12px;
        padding: 16px;
    }

    .calling-report .cr-lead-form-actions {
        display: flex;
        justify-content: flex-end;
        flex-wrap: wrap;
        gap: 8px;
    }

    .calling-report .cr-lead-error,
    .calling-report .cr-lead-success {
        margin: 0;
        padding: 9px 12px;
        border-radius: 6px;
        font-size: 13px;
    }

    .calling-report .cr-lead-error {
        background: #fee2e2;
        color: #991b1b;
    }

    .calling-report .cr-lead-success {
        background: #dcfce7;
        color: #166534;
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

    .calling-report .cr-button.cr-not-interested {
        background: #dc2626;
        color: #fff;
        border-color: #b91c1c;
    }

    .calling-report .cr-button.cr-not-interested:hover {
        background: #b91c1c;
    }

    .calling-report .cr-button.cr-not-interested:disabled {
        background: #fee2e2;
        color: #991b1b;
        border-color: #fecaca;
        cursor: default;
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


    .calling-report { gap: 8px; }
    .calling-report .cr-title { font-size: 20px; }
    .calling-report .cr-panel-header { padding: 7px 12px; gap: 5px; }
    .calling-report .cr-cards { grid-template-columns: repeat(5,minmax(0,1fr)); padding: 7px; gap: 7px; }
    .calling-report .cr-card { padding: 8px 10px; border-radius: 7px; }
    .calling-report .cr-card-number { font-size: 20px; margin-top: 1px; }
    .calling-report .cr-card-icon { padding: 5px; }
    .calling-report .cr-card-icon svg { width: 17px; height: 17px; }
    .calling-report .cr-filters { grid-template-columns: repeat(6,minmax(0,1fr)); padding: 8px 12px; gap: 7px; }
    .calling-report .cr-input { min-height: 30px; padding: 4px 7px; }
    .calling-report .cr-actions { padding: 0 12px 8px; }
    .calling-report .cr-table { min-width: 850px; font-size: 12px; }
    .calling-report .cr-table th, .calling-report .cr-table td { padding: 6px 7px; }
    .calling-report .cr-avatar { display: none; }
    .calling-report .cr-detail { margin-top: 1px; }
    .calling-report .cr-button { padding: 4px 7px; font-size: 11px; }
    .calling-report .cr-mobile-call { margin-top: 6px; background: #059669; color: white; border-color: #059669; }
    .calling-report .cr-mobile-call:hover { background: #047857; }
    .calling-report .cr-mobile-call:disabled { opacity: .65; cursor: wait; }
    .cr-call-feedback { display:block; max-width: 220px; white-space:normal; overflow-wrap:anywhere; font-size:11px; margin-top:4px; }
    .cr-call-feedback[data-error="true"] { color:#b91c1c; }
    .cr-call-feedback[data-error="false"] { color:#166534; }
    .calling-report .cr-row-actions { flex-wrap: wrap; }
    .calling-report .cr-badge { padding: 2px 5px; }
    .calling-report .cr-pagination { padding: 8px; }
    .calling-report .cr-history-row > td { padding: 8px 12px 12px; background: #f4f7fb; }
    .cr-inline-history { border-left: 3px solid #2563eb; padding: 10px 12px; }
    .cr-inline-head { display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:8px; }
    .cr-inline-body { display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap:8px; }
    .cr-inline-body > strong, .cr-inline-body > p { grid-column:1 / -1; }
    .cr-history-entry { background:white; }
    .cr-lead-detail-actions { justify-content:flex-end; }
    .cr-followups { margin-top:12px; padding-top:12px; border-top:1px solid #e1e7ef; }
    .cr-history-chevron { transition: transform .15s; }
    [data-history-url][aria-expanded="true"] .cr-history-chevron { transform: rotate(180deg); }
    .cr-history-entry { border:1px solid #e1e7ef; border-radius:8px; padding:10px; margin-bottom:8px; }
    .cr-history-entry p { margin:4px 0; white-space:pre-wrap; overflow-wrap:anywhere; }
    .cr-history-entry audio { width: min(100%, 420px); height: 36px; display:block; margin-top:6px; }
    @media(min-width:1001px) {
        .calling-report .cr-cards-with-sales { grid-template-columns: repeat(6, minmax(0, 1fr)); }
        .calling-report .cr-cards-with-after-demo {
            grid-template-columns: repeat(auto-fit, minmax(145px, 1fr));
        }
    }

    @media(max-width:1000px){ .calling-report .cr-filters { grid-template-columns:repeat(3,minmax(0,1fr)); } .calling-report .cr-cards { grid-template-columns:repeat(3,minmax(0,1fr)); } }
    @media(max-width:540px){ .calling-report .cr-filters,.calling-report .cr-cards { grid-template-columns:repeat(2,minmax(0,1fr)); } }


    /* Expanded Call History and Feedback — isolated from Lead Details */
    .calling-report .cr-history-row > .cr-call-history-cell {
        padding: 10px 12px;
        background: #fff8d9;
        vertical-align: top;
    }

    .calling-report .cr-call-history-panel {
        border-left: 3px solid #e9ad28;
        padding: 8px 10px 10px;
        color: #171717;
        font-size: 12px;
        line-height: 1.45;
        white-space: normal;
        container-type: inline-size;
    }

    .calling-report .cr-call-history-panel .cr-inline-head {
        margin-bottom: 6px;
        align-items: flex-start;
    }

    .calling-report .cr-call-history-title {
        display: block;
        font-size: 14px;
        font-weight: 750;
        color: #151515;
    }

    .calling-report .cr-call-history-panel .cr-detail {
        color: #555;
        font-size: 11px;
        overflow-wrap: anywhere;
    }

    .calling-report .cr-call-history-panel [data-history-close] {
        flex-shrink: 0;
        background: #fffdf6;
        border: 1px solid #eadfb8;
        color: #1f2937;
    }

    .calling-report .cr-call-history-panel [data-history-body] {
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 8px;
        align-items: stretch;
    }

    .calling-report .cr-call-history-panel [data-followups-body] {
        grid-template-columns: minmax(0, 1fr);
        gap: 8px;
    }

    .calling-report .cr-call-history-panel .cr-history-entry {
        min-width: 0;
        margin: 0;
        padding: 8px;
        border: 1px solid #e8cf80;
        border-radius: 7px;
        background: #fffdf7;
        color: #171717;
        overflow-wrap: anywhere;
    }

    .calling-report .cr-call-history-panel .cr-history-entry-title {
        display: flex;
        align-items: flex-start;
        gap: 5px;
        margin-bottom: 4px;
        line-height: 1.35;
    }

    .calling-report .cr-call-history-panel .cr-history-entry-title strong {
        min-width: 0;
        font-weight: 750;
    }

    .calling-report .cr-call-history-panel .cr-history-select {
        flex: 0 0 auto;
        margin: 1px 0 0;
    }

    .calling-report .cr-call-history-panel .cr-history-select input {
        width: 13px;
        height: 13px;
        margin: 0;
        cursor: pointer;
        accent-color: #b7791f;
    }

    .calling-report .cr-call-history-panel .cr-history-entry p {
        margin: 3px 0;
        white-space: pre-wrap;
        overflow-wrap: anywhere;
    }

    .calling-report .cr-call-history-panel .cr-history-entry .cr-history-remarks,
    .calling-report .cr-call-history-panel .cr-history-entry .cr-feedback-note {
        padding: 2px 5px;
        border-radius: 4px;
        background: #fce0ef;
        color: #171717;
        line-height: 1.45;
    }

    .calling-report .cr-call-history-panel .cr-feedback-note {
        width: fit-content;
        max-width: 100%;
    }

    .calling-report .cr-call-history-panel .cr-history-entry audio {
        display: block;
        width: 100%;
        max-width: 100%;
        min-width: 0;
        height: 36px;
        margin: 5px 0 3px;
    }

    .calling-report .cr-call-history-panel .cr-history-entry a {
        display: inline-block;
        color: #17202c;
        font-size: 11px;
        text-decoration: none;
    }

    .calling-report .cr-call-history-panel .cr-history-entry a:hover {
        text-decoration: underline;
    }

    .calling-report .cr-call-history-panel .cr-followups {
        margin-top: 16px;
        padding-top: 10px;
        border-top: 1px solid #efe0ae;
    }

    .calling-report .cr-call-history-panel .cr-feedback-title {
        font-size: 12px;
        font-weight: 750;
        color: #151515;
    }

    .calling-report .cr-call-history-panel [data-history-more],
    .calling-report .cr-call-history-panel [data-followups-more] {
        margin-top: 8px;
    }

    .calling-report .cr-call-history-panel .cr-audio-error,
    .calling-report .cr-call-history-panel .cr-history-load-error,
    .calling-report .cr-call-history-panel [data-followups-error] {
        color: #b91c1c;
    }

    @container (max-width: 930px) {
        .calling-report .cr-call-history-panel [data-history-body] {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }
    }

    @container (max-width: 690px) {
        .calling-report .cr-call-history-panel [data-history-body] {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }

    @container (max-width: 440px) {
        .calling-report .cr-call-history-panel [data-history-body] {
            grid-template-columns: minmax(0, 1fr);
        }
    }


    /* Freeze the real table header while preserving horizontal scrolling. */
    .calling-report .cr-scroll > .cr-table > thead {
        position: relative;
        z-index: 5;
        transform: translateY(var(--history-header-offset, 0px));
    }

    .calling-report .cr-scroll > .cr-table > thead > tr > th {
        background: #f8fafc;
        box-shadow: inset 0 -1px 0 #e1e7ef;
    }

</style>


<div class="calling-report">

    {{-- Page Header --}}

    <header class="cr-header">

        <div>

            <h1 class="cr-title">{{ $title }}</h1>

            <p class="cr-subtitle">
                {{ $withoutLead
                    ? 'Calls with no linked lead, latest first.'
                    : 'One row per lead. Open View History to see its calls.' }}
            </p>

        </div>

        <div class="cr-header-actions">
            
            <button type="button" class="cr-button cr-primary" id="cr-open-lead-dialog"
                aria-haspopup="dialog" aria-controls="cr-lead-dialog">
                <i data-lucide="plus" class="cr-icon" aria-hidden="true"></i>
                Add Lead
            </button>

            <a href="{{ route($reportRoute) }}" class="cr-button">
                <i data-lucide="refresh-cw" class="cr-icon" aria-hidden="true"></i>
                Refresh
            </a>

            @if($withoutLead)
                <a href="{{ route('calling-crm.index') }}" class="cr-button">Back to Calling Leads</a>
            @else
                <a href="{{ route('calling-crm.without-lead') }}" class="cr-button">Calls Without Lead</a>
            @endif
        </div>
    </header>


    
        <div id="cr-lead-success" class="cr-lead-success" role="status"
            @if(!session('calling_crm_lead_updated')) hidden @endif>{{ session('calling_crm_lead_updated') }}</div>

        <dialog id="cr-lead-dialog" class="cr-lead-dialog" aria-labelledby="cr-lead-dialog-title">
            <div class="cr-panel-header">
                <h2 id="cr-lead-dialog-title" class="cr-panel-title">Add Lead</h2>
            </div>

            <form id="cr-lead-form" class="cr-lead-form"
                action="{{ route('calling-crm.leads.store') }}" method="POST">
                @csrf
                <input type="hidden" name="_method" value="PATCH" disabled>

                <div class="cr-lead-error" role="alert" hidden data-lead-error></div>

                <div class="cr-field">
                    <label for="cr-lead-name">Lead Name *</label>
                    <input id="cr-lead-name" class="cr-input" name="name" type="text"
                        maxlength="255" autocomplete="name" required autofocus>
                </div>

                <div class="cr-field">
                    <label for="cr-lead-company">Company Name</label>
                    <input id="cr-lead-company" class="cr-input" name="company_name" type="text"
                        maxlength="255" autocomplete="organization">
                </div>

                <div class="cr-field">
                    <label for="cr-lead-mobile">Mobile Number *</label>
                    <input id="cr-lead-mobile" class="cr-input" name="mobile" type="tel"
                        maxlength="20" autocomplete="tel" required>
                </div>

                <div class="cr-field">
                    <label for="cr-lead-city">City</label>
                    <input id="cr-lead-city" class="cr-input" name="city" type="text"
                        maxlength="100" autocomplete="address-level2">
                </div>

                <div class="cr-field">
                    <label for="cr-lead-state">State</label>
                    <input id="cr-lead-state" class="cr-input" name="state" type="text"
                        maxlength="100" autocomplete="address-level1">
                </div>

                <div class="cr-field">
                    <label for="cr-lead-alternate-mobile">Alternate Mobile Number</label>
                    <input id="cr-lead-alternate-mobile" class="cr-input" name="alternate_mobile"
                        type="tel" maxlength="20">
                </div>

                <div class="cr-lead-form-actions">
                    <button type="button" class="cr-button" data-lead-cancel>Cancel</button>
                    <button type="submit" class="cr-button cr-primary">Save Lead</button>
                </div>
            </form>
        </dialog>
   

    {{-- Calling Overview Cards --}}

    @foreach($overviewSections as $section)

        <section class="cr-panel">

            <div class="cr-panel-header">

                <h2 class="cr-panel-title">
                    {{ $section['title'] }}
                </h2>

                <span class="cr-subtitle">{{ $section['subtitle'] }}</span>

            </div>

            @php
                $showSectionSalesCard = $section['show_sales'];
                $sectionCards = $showSectionSalesCard ? [...$overviewCards, $salesCard] : $overviewCards;
            @endphp

            <div @class([
                'cr-cards',
                'cr-cards-with-sales' => $showSectionSalesCard,
                'cr-cards-with-after-demo' => !$withoutLead,
            ])>

                @foreach($sectionCards as $card)

                    @php

                        $params = array_merge(
                            $cardFilters,
                            [
                                'date_range' => $section['range'],
                            ]
                        );

                        if ($section['range'] !== 'custom') {
                            unset($params['date_from'], $params['date_to']);
                        }

                        if ($card['key'] === 'missed') {
                            // Do not discard an existing non-missed call type filter.
                            if (!empty($params['call_type']) && $params['call_type'] !== 'missed') {
                                $params['status'] = 'missed';
                            } else {
                                $params['call_type'] = 'missed';
                            }
                        }

                        if ($card['status'] !== null) {
                            $params['status'] = $card['status'];
                        }

                        $cardCount = $section['counts'][$card['key']] ?? 0;
                        $cardUrl = $card['key'] === 'sales'
                            ? route('calling-crm.sales', array_merge($params, ['from_call_history' => 1]))
                            : route($reportRoute, $params) . '#calling-leads';

                    @endphp

                    <a href="{{ $cardUrl }}" class="cr-card">

                        <div>

                            <span class="cr-card-label">

                                {{ $section['range'] === 'today' ? 'Today' : 'Total' }}

                                {{ $card['label'] }}
                                @if($card['key'] === 'sales' && $section['range'] !== 'all')
                                    (by call date)
                                @elseif($card['key'] === 'not_interested_after_demo')
                                    (Leads)
                                @endif

                            </span>

                            <strong class="cr-card-number">

                                {{ number_format($cardCount) }}

                            </strong>
                            @if($card['key'] === 'total')
                                <span class="cr-detail">All call attempts, including repeat calls</span>
                            @endif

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
            action="{{ route($reportRoute) }}">


            @if(!$withoutLead && !empty($filters['lead_id']))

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

                @unless($withoutLead)
                <div class="cr-field">
                    <label for="cr-hot-only">Lead Type</label>
                    <select id="cr-hot-only" name="hot_only" class="cr-input">
                        <option value="">All Leads</option>
                        <option value="1" @selected(!empty($filters['hot_only']))>Interested Leads Only</option>
                    </select>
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
                @endunless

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

                @if($canFilterEmployees)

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

                <button type="submit"
                    class="cr-button cr-primary">

                    <i data-lucide="filter"
                        class="cr-icon"></i>

                    Apply Filters

                </button>

                @unless($withoutLead)
                <button type="submit"
                    name="export_leads"
                    value="1"
                    class="cr-button cr-export">

                    <i data-lucide="download"
                        class="cr-icon"></i>

                    Export Leads

                </button>
                @endunless

                <a href="{{ route($reportRoute) }}"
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

                    {{ $withoutLead
                        ? 'Calls Without Lead'
                        : ($selectedStatus === 'not_interested_after_demo'
                            ? 'Not Interested After Demo'
                            : 'Leads With Call History') }}

                </h2>

                <p class="cr-subtitle">

                    Showing

                    {{ $histories->firstItem() ?? 0 }}

                    –

                    {{ $histories->lastItem() ?? 0 }}

                    of

                    {{ number_format($histories->total()) }}
                    {{ $withoutLead ? 'calls' : 'leads' }}
                    @if(!$withoutLead)
                        <span class="cr-detail">One row per lead; total calls above include repeat calls and sold leads.</span>
                    @endif

                </p>

            </div>

            <div class="cr-badge cr-blue">

                <i data-lucide="history"
                    class="cr-icon"></i>

                Latest Calls First

            </div>

        </div>


        {{-- Inactive Employees --}}

        @if($canFilterEmployees)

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
                data-url="{{ route($reportRoute, $activityParams) }}"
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

        @if(session('calling_crm_sale_success'))
            <p class="cr-lead-success" role="status">
                {{ session('calling_crm_sale_success') }}
            </p>
        @endif

        @error('sale')
            <p class="cr-lead-error" role="alert">{{ $message }}</p>
        @enderror

        @if(session('calling_crm_not_interested_success'))
            <p class="cr-lead-success" role="status">{{ session('calling_crm_not_interested_success') }}</p>
        @endif

        @error('not_interested')
            <p class="cr-lead-error" role="alert">{{ $message }}</p>
        @enderror

        @if(session('call_history_delete_status'))
            <p class="cr-history-delete-toolbar" role="status">{{ session('call_history_delete_status') }}</p>
        @endif

        @if($canDeleteHistory)
            @if($errors->has('history_ids') || $errors->has('history_ids.*'))
                <p class="cr-history-delete-toolbar" role="alert">
                    Select between 1 and 500 valid call records.
                </p>
            @endif

            <form id="cr-delete-history-form" class="cr-history-delete-toolbar"
                method="POST" action="{{ route('calling-crm.history.bulk-delete') }}"
                data-inline-selection="{{ $withoutLead ? '0' : '1' }}">
                @csrf
                @method('DELETE')

                <button type="submit" class="cr-button" disabled>Delete Selected</button>
                <span data-delete-count aria-live="polite">0 selected</span>
                @unless($withoutLead)
                    <span class="cr-detail">Open View History to select individual calls.</span>
                @endunless
            </form>
        @endif

        {{-- Main Table --}}

        <div class="cr-scroll">

            <table class="cr-table">

                <thead>

                    <tr>

                        <th>#</th>

                        <th>Lead / Customer</th>





                        <th>{{ $withoutLead ? 'Employee' : 'Assigned User' }}</th>

                        <th>Call Source</th>

                        <th>Call Status</th>

                        <th scope="col">Latest Call Type</th>

                        <th>Call Date & Time</th>



                        <th>Duration / Calls</th>

                        <th scope="col">Feedback</th>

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

                            // Preserve the actual caller for individual call history / feedback.
                            $employeeName = $employee?->name
                                ?: 'Unknown User';

                            // In the lead list show the current assignment, not the last caller.
                            // Calls without a lead still show their actual calling employee.
                            $displayEmployeeName = $withoutLead
                                ? $employeeName
                                : ($lead?->assignedUser?->name ?: 'Unassigned');
                            $displayEmployeeId = $withoutLead
                                ? $call->user_id
                                : $lead?->assigned_to;

                            $mobile = $call->mobile
                                ?: $lead?->mobile;

                            $categoryName = $lead?->leadCategory?->name
                                ?: '—';

                            $canShowLeadDetails = $lead && !$lead->trashed()
                                && ($isSuperAdmin || (int) $lead->company_id === (int) auth()->user()->company_id);

                            $canEditLead = $canShowLeadDetails
                                && (int) $lead->company_id === (int) auth()->user()->company_id
                                && (
                                    auth()->user()->hasAnyRole(['super_admin', 'admin'])
                                    || in_array((int) $lead->assigned_to, $visibleUserIds ?? [], true)
                                );

                            $canMarkSale = $canEditLead && !$lead->status?->is_converted;

                            $canMarkNotInterested = $canShowLeadDetails
                                && auth()->user()->is_active
                                && auth()->user()->can('calling-crm.view')
                                && auth()->user()->can('leads.update')
                                && auth()->user()->canWorkOnLeads('normal')
                                && !$lead->status?->is_converted
                                && $lead->call_status !== \App\Models\Lead::SALE_CALL_STATUS
                                && (
                                    $isSuperAdmin
                                    || (
                                        (int) $lead->company_id === (int) auth()->user()->company_id
                                        && (
                                            auth()->user()->hasRole('admin')
                                            || in_array((int) $lead->assigned_to, $visibleUserIds ?? [], true)
                                        )
                                    )
                                );

                            $alreadyNotInterested = $lead
                                && str_replace([' ', '-'], '_', strtolower(trim((string) $lead->call_status))) === 'not_interested';

                            $callStatus = (string) $call->call_status;
                            $normalizedCallStatus = str_replace([' ', '-'], '_', strtolower(trim($callStatus)));
                            if (in_array($normalizedCallStatus, ['demo_sent', 'demo_send'], true)) {
                                $callStatus = 'demo_sent';
                            } elseif ($normalizedCallStatus === 'not_interested') {
                                $callStatus = 'not_interested';
                            }

                            $latestCallType = $call->lead_id
                                ? $call->latest_call_type
                                : $call->call_type;
                            $feedback = $call->latest_follow_up_note;

                            $dialed = $isDialedCall($call);

                            $callDate = (
                                $call->call_at
                                    ?? $call->created_at
                            )?->copy()->setTimezone($reportTimezone);

                            $callCount = $lead
                                ? (int) $lead->call_histories_count
                                : 1;

                            $rowId = 'call-details-' . $call->id;

                            $canCallMobile = $lead
                                && !$lead->trashed()
                                && auth()->user()->is_active
                                && !$lead->do_not_call
                                && filled($lead->mobile)
                                && (int) $lead->company_id === (int) auth()->user()->company_id
                                && (auth()->user()->hasAnyRole(['super_admin', 'admin'])
                                    || in_array((int) $lead->assigned_to, $visibleUserIds ?? [], true));

                            $canSetReminder = $lead
                                && !$lead->trashed()
                                && auth()->user()->is_active
                                && (
                                    $isSuperAdmin
                                    || (
                                        (int) $lead->company_id === (int) auth()->user()->company_id
                                        && (int) $lead->assigned_to === (int) auth()->id()
                                    )
                                );

                            $canMarkInterested = $canShowLeadDetails
                                && auth()->user()->is_active
                                && (
                                    $isSuperAdmin
                                    || in_array((int) $lead->assigned_to, $visibleUserIds ?? [], true)
                                );

                        @endphp

                        <tr>

                            {{-- Serial Number --}}

                            <td>

                                @if($canDeleteHistory && $withoutLead)
                                    <input type="checkbox" class="cr-history-select" form="cr-delete-history-form"
                                        name="history_ids[]" value="{{ $call->id }}"
                                        aria-label="Select call {{ $call->id }}">
                                @endif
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

                                        @if($lead?->status?->is_converted)
                                            <span class="cr-badge cr-green">Sale</span>
                                        @endif

                                        @if($lead?->temperature === 'hot')
                                            <span class="hot-lead-dot" role="img" aria-label="Hot Lead" title="Hot Lead"></span>
                                        @endif

                                        @if($call->lead_id)

                                            <span class="cr-detail">

                                                Lead ID: {{ $call->lead_id }}

                                            </span>

                                        @else

                                            <span class="cr-badge cr-amber">

                                                No Lead

                                            </span>

                                        @endif

                                        @if($mobile)
                                            <a class="cr-mobile cr-detail" href="tel:{{ preg_replace('/[^0-9+]/', '', $mobile) }}">{{ $mobile }}</a>
                                        @endif
                                        <span class="cr-detail">{{ $categoryName }}</span>
                                    </div>

                                </div>

                            </td>


                            {{-- Current Assigned User (actual caller for Without Lead) --}}

                            <td>

                                <div class="cr-person">

                                    <span class="cr-avatar cr-user-avatar">

                                        {{ mb_strtoupper(mb_substr($displayEmployeeName, 0, 1)) }}

                                    </span>

                                    <div>

                                        <strong class="cr-name">

                                            {{ $displayEmployeeName }}

                                        </strong>

                                        <span class="cr-detail">

                                            {{ $withoutLead ? 'User ID' : 'Assigned User ID' }}: {{ $displayEmployeeId ?? '—' }}

                                        </span>

                                    </div>

                                </div>

                            </td>


                            {{-- Call Source --}}

                            <td>

                                @if($call->call_type === 'manual_status')

                                    <span class="cr-badge cr-red">Manual Update</span>

                                @elseif($dialed)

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

                                @if($call->call_type !== 'manual_status' && ($call->call_type || $call->direction))

                                    <span class="cr-detail">

                                        {{ ucfirst($call->call_type ?: $call->direction) }}

                                    </span>

                                @endif

                                @if($canCallMobile)
                                    <div>
                                        <button type="button" class="cr-button cr-mobile-call"
                                            data-mobile-call-url="{{ route('leads.call-on-mobile', $lead) }}"
                                            title="Call {{ $lead->mobile }} on your registered mobile">
                                            <i data-lucide="phone-call" class="cr-icon"></i>
                                            <span data-mobile-call-label>Call</span>
                                        </button>
                                        <span class="cr-call-feedback" data-mobile-call-feedback role="status" aria-live="polite"></span>
                                    </div>
                                @endif

                            </td>


                            {{-- Actual Call Status --}}

                            <td>

                                <span class="cr-badge cr-{{ $call->call_type === 'missed' ? 'red' : ($statusColors[$callStatus] ?? 'gray') }}">

                                    {{ $call->call_type === 'missed' ? 'Missed Call' : $statusLabel($callStatus) }}

                                </span>

                            </td>


                            {{-- Latest visible history for the lead, or the standalone call type. --}}
                            <td>
                                @if($latestCallType)
                                    <span class="cr-badge cr-{{ in_array($latestCallType, ['missed', 'rejected'], true) ? 'red' : 'blue' }}">
                                        {{ $latestCallType === 'missed' ? 'Missed Call' : $statusLabel($latestCallType) }}
                                    </span>
                                @else
                                    —
                                @endif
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


                            {{-- Current Call Duration --}}

                            <td>

                                <span class="cr-badge cr-green">

                                    <i data-lucide="clock-3"
                                        class="cr-icon"></i>

                                    {{ $formatDuration($call->call_duration) }}

                                </span>
                                <span class="cr-detail">{{ $callCount }} calls</span>

                            </td>

                            <td>
                                <div
                                    @if($call->lead_id) data-lead-feedback="{{ $call->lead_id }}" @endif
                                    style="min-width: 180px; max-width: 280px; white-space: pre-wrap; overflow-wrap: anywhere;">{{ filled($feedback) ? $feedback : '—' }}</div>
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
                                            data-lead-id="{{ $lead->id }}"
                                            data-lead-mobile="{{ $lead->mobile ?: $mobile }}"
                                            data-lead-category="{{ $categoryName }}"
                                            data-lead-employee="{{ $employeeName }}"
                                            data-lead-status="{{ $statusLabels[$callStatus] ?? ucwords(str_replace('_', ' ', $callStatus)) }}"
                                            aria-haspopup="dialog">

                                            <i data-lucide="bell-plus"
                                                class="cr-icon"></i>

                                            Feedback

                                        </button>

                                    @endif


                                    @if($canShowLeadDetails)
                                        <button type="button" class="cr-button" data-lead-details-toggle
                                            aria-expanded="false" aria-controls="cr-lead-details-{{ $call->id }}">
                                            <span data-lead-details-label>View Details</span>
                                        </button>
                                    @endif

                                    <button type="button"
                                        class="cr-button"
                                        data-history-url="{{ route('calling-crm.history', ['history' => $call->id]) }}"
                                        data-history-name="{{ $leadName }} · {{ $mobile }}"
                                        @if($call->lead_id) data-history-lead-id="{{ $call->lead_id }}" @endif
                                        aria-expanded="false"
                                        aria-controls="cr-inline-history-{{ $call->id }}">

                                        <i data-lucide="history"
                                            class="cr-icon"></i>

                                        <span data-history-label>View History</span>
                                        <i data-lucide="chevron-down" class="cr-icon cr-history-chevron"></i>

                                    </button>

                                    @if($canMarkNotInterested)
                                        @if($alreadyNotInterested)
                                            <button type="button" class="cr-button cr-not-interested" disabled
                                                title="Already Not Interested" aria-label="Already Not Interested">NT</button>
                                        @else
                                            <form method="POST"
                                                action="{{ route('calling-crm.leads.not-interested', ['lead' => $lead->id]) }}"
                                                onsubmit="if (!confirm('Mark this lead as Not Interested?')) return false; this.querySelector('button[type=submit]').disabled = true;">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit" class="cr-button cr-not-interested"
                                                    title="Mark Not Interested" aria-label="Mark Not Interested">NT</button>
                                            </form>
                                        @endif
                                    @endif

                                </div>

                            </td>

                        </tr>
                        @if($canShowLeadDetails)
                            <tr class="cr-history-row" id="cr-lead-details-{{ $call->id }}" hidden>
                                <td colspan="10">
                                    <div class="cr-inline-history">
                                        <div class="cr-inline-head">
                                            <strong>Lead Details</strong>

                                            <div class="cr-row-actions cr-lead-detail-actions">
                                                @can('leads.update')
                                                    @if($canEditLead)
                                                        <button type="button" class="cr-button" data-lead-edit
                                                            aria-haspopup="dialog" aria-controls="cr-lead-dialog"
                                                            data-lead-update-url="{{ route('calling-crm.leads.update', ['lead' => $lead->id]) }}"
                                                            data-name="{{ $lead->name }}"
                                                            data-company-name="{{ $lead->company_name }}"
                                                            data-mobile="{{ $lead->mobile }}"
                                                            data-city="{{ $lead->city }}"
                                                            data-state="{{ $lead->state }}"
                                                            data-alternate-mobile="{{ $lead->alternate_mobile }}">
                                                            Edit Lead
                                                        </button>
                                                    @endif
                                                @endcan
                                                @can('leads.update')
                                                    @if($canMarkSale)
                                                        <form method="POST"
                                                            action="{{ route('calling-crm.leads.sale', ['lead' => $lead->id]) }}"
                                                            onsubmit="return confirm('Mark this lead as sale?')">
                                                            @csrf
                                                            @method('PATCH')

                                                            <button type="submit" class="cr-button cr-primary">
                                                                Mark as Sale
                                                            </button>
                                                        </form>
                                                    @endif
                                                @endcan


                                                @if($canMarkInterested)
                                                    <form method="POST" action="{{ route('calling-crm.hot.update', ['lead' => $lead->id]) }}">
                                                        @csrf
                                                        @method('PATCH')

                                                        <input type="hidden" name="is_hot" value="{{ $lead->temperature === 'hot' ? 0 : 1 }}">

                                                        <button type="submit" class="cr-button">
                                                            {{ $lead->temperature === 'hot' ? 'Remove Interest' : 'Interested lead' }}
                                                        </button>
                                                    </form>
                                                @endif
                                            </div>

                                        </div>

                                        <dl class="cr-inline-body cr-lead-details">
                                            @foreach([
                                                'Lead Name' => $lead->name,
                                                'Company Name' => $lead->company_name,
                                                'Mobile Number' => $lead->mobile,
                                                'City' => $lead->city,
                                                'State' => $lead->state,
                                                'Alternate Mobile Number' => $lead->alternate_mobile,
                                            ] as $fieldLabel => $fieldValue)
                                                <div>
                                                    <dt>{{ $fieldLabel }}</dt>
                                                    <dd>{{ filled($fieldValue) ? $fieldValue : '—' }}</dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    </div>
                                </td>
                            </tr>
                        @endif
                        <tr class="cr-history-row" id="cr-inline-history-{{ $call->id }}" hidden>
                            <td colspan="10" class="cr-call-history-cell">
                                <div class="cr-inline-history cr-call-history-panel">
                                    <div class="cr-inline-head">
                                        <div>
                                            <strong class="cr-call-history-title">Complete Call History</strong>
                                            <div class="cr-detail">{{ $leadName }} · {{ $mobile }}</div>
                                        </div>
                                        <button type="button" class="cr-button" data-history-close>Hide History ▲</button>
                                    </div>
                                    <div class="cr-inline-body" data-history-body aria-live="polite"></div>
                                    <button type="button" class="cr-button" data-history-more hidden>Load older calls</button>
                                    @if($call->lead_id)
                                        <section class="cr-followups" data-history-followups>
                                            <div class="cr-inline-head"><strong class="cr-feedback-title">Feedbacks</strong></div>
                                            <div class="cr-inline-body" data-followups-body aria-live="polite"></div>
                                            <button type="button" class="cr-button" data-followups-more hidden>Load older Feedbacks</button>
                                        </section>
                                    @endif
                                </div>
                            </td>
                        </tr>

                    @empty

                        <tr>

                            <td colspan="10"
                                class="cr-empty">

                                {{ $withoutLead ? 'No unlinked calls found.' : 'No leads match the selected filters.' }}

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
    document.querySelectorAll('[data-lead-details-toggle]').forEach(button => {
        const panel = document.getElementById(button.getAttribute('aria-controls'));
        const label = button.querySelector('[data-lead-details-label]');

        function setExpanded(expanded) {
            panel.hidden = !expanded;
            button.setAttribute('aria-expanded', String(expanded));
            label.textContent = expanded ? 'Hide Details' : 'View Details';
        }

        button.addEventListener('click', () => setExpanded(panel.hidden));

        if (window.location.hash === '#' + panel.id) {
            setExpanded(true);
        }
    });

    const leadDialog = document.getElementById('cr-lead-dialog');
    if (leadDialog) {
        const openButton = document.getElementById('cr-open-lead-dialog');
        const leadForm = document.getElementById('cr-lead-form');
        const cancelButton = leadForm.querySelector('[data-lead-cancel]');
        const saveButton = leadForm.querySelector('[type="submit"]');
        const errorNotice = leadForm.querySelector('[data-lead-error]');
        const successNotice = document.getElementById('cr-lead-success');

        const dialogTitle = document.getElementById('cr-lead-dialog-title');
        const methodInput = leadForm.elements.namedItem('_method');
        const createUrl = leadForm.action;
        let editingPanelId = null;

        function openLeadForm(button = null) {
            leadForm.reset();
            const isEditing = button !== null;
            editingPanelId = isEditing ? button.closest('tr').id : null;
            leadForm.action = isEditing ? button.dataset.leadUpdateUrl : createUrl;
            methodInput.disabled = !isEditing;
            dialogTitle.textContent = isEditing ? 'Edit Lead' : 'Add Lead';
            saveButton.textContent = isEditing ? 'Update Lead' : 'Save Lead';
            errorNotice.hidden = true;

            if (isEditing) {
                const fields = {
                    name: 'name',
                    company_name: 'companyName',
                    mobile: 'mobile',
                    city: 'city',
                    state: 'state',
                    alternate_mobile: 'alternateMobile'
                };

                Object.entries(fields).forEach(([field, dataKey]) => {
                    leadForm.elements.namedItem(field).value = button.dataset[dataKey] ?? '';
                });
            }

            leadDialog.showModal();
        }

        openButton?.addEventListener('click', () => openLeadForm());
        document.querySelectorAll('[data-lead-edit]').forEach(button => {
            button.addEventListener('click', () => openLeadForm(button));
        });
        cancelButton.addEventListener('click', () => leadDialog.close());
        leadDialog.addEventListener('cancel', event => {
            if (saveButton.disabled) event.preventDefault();
        });

        leadForm.addEventListener('submit', async event => {
            event.preventDefault();
            if (saveButton.disabled) return;

            saveButton.disabled = true;
            cancelButton.disabled = true;
            saveButton.textContent = 'Saving…';
            errorNotice.hidden = true;
            successNotice.hidden = true;

            try {
                const response = await fetch(leadForm.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: new FormData(leadForm)
                });
                const data = await response.json().catch(() => null);

                if (!response.ok || data?.success !== true) {
                    const validationErrors = Object.values(data?.errors ?? {}).flat();
                    errorNotice.textContent = validationErrors.join(' ')
                        || (response.status === 419
                            ? 'Your session expired. Refresh the page and try again.'
                            : response.status === 403
                                ? (data?.message || 'You do not have permission to save this lead.')
                                : 'Unable to save this lead. Please try again.');
                    errorNotice.hidden = false;
                    return;
                }

                if (editingPanelId) {
                    window.history.replaceState(null, '', '#' + editingPanelId);
                    window.location.reload();
                    return;
                }

                leadForm.reset();
                successNotice.textContent = data.message;
                successNotice.hidden = false;
                leadDialog.close();
            } catch {
                errorNotice.textContent = 'Unable to reach the server. Please try again.';
                errorNotice.hidden = false;
            } finally {
                saveButton.disabled = false;
                cancelButton.disabled = false;
                saveButton.textContent = editingPanelId ? 'Update Lead' : 'Save Lead';
            }
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Custom Date Fields
    |--------------------------------------------------------------------------
    */

    let mobileCallPending = false;
    let mobileCallCooldown = 0;
    document.querySelectorAll('[data-mobile-call-url]').forEach(button => {
        button.addEventListener('click', async () => {
            if (mobileCallPending || Date.now() < mobileCallCooldown) return;
            const label = button.querySelector('[data-mobile-call-label]');
            const feedback = button.parentElement.querySelector('[data-mobile-call-feedback]');
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
            if (!csrf) { feedback.dataset.error = 'true'; feedback.textContent = 'Session token missing. Refresh the page.'; return; }
            mobileCallPending = true;
            document.querySelectorAll('[data-mobile-call-url]').forEach(el => el.disabled = true);
            label.textContent = 'Sending...';
            feedback.textContent = '';
            try {
                const response = await fetch(button.dataset.mobileCallUrl, {
                    method: 'POST', credentials: 'same-origin',
                    headers: {'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf},
                    body: JSON.stringify({})
                });
                const data = await response.json().catch(() => ({}));
                if (!response.ok || data.status !== true) throw new Error(data.message || 'Unable to send call to mobile (HTTP ' + response.status + ').');
                label.textContent = 'Sent ✓';
                feedback.dataset.error = 'false';
                feedback.textContent = data.message || 'Call request sent to mobile.';
            } catch (error) {
                label.textContent = 'Call';
                feedback.dataset.error = 'true';
                feedback.textContent = error.message || 'Unable to send call.';
            } finally {
                mobileCallPending = false;
                mobileCallCooldown = Date.now() + 2000;
                setTimeout(() => {
                    label.textContent = 'Call';
                    if (!mobileCallPending) document.querySelectorAll('[data-mobile-call-url]').forEach(el => el.disabled = false);
                }, 2000);
            }
        });
    });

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

    const deleteHistoryForm = document.getElementById('cr-delete-history-form');
    const deleteHistoryButton = deleteHistoryForm?.querySelector('button[type="submit"]');
    const deleteHistoryCount = deleteHistoryForm?.querySelector('[data-delete-count]');
    const showInlineHistoryCheckboxes = deleteHistoryForm?.dataset.inlineSelection === '1';

    function selectedHistoryCount() {
        if (!deleteHistoryForm) return 0;

        return Array.from(deleteHistoryForm.elements).filter(
            input => input.name === 'history_ids[]' && input.checked
        ).length;
    }

    function updateHistorySelection() {
        if (!deleteHistoryForm) return;

        const count = selectedHistoryCount();
        deleteHistoryButton.disabled = count === 0 || count > 500;
        deleteHistoryCount.textContent = count > 500
            ? count + ' selected. Select up to 500 calls at a time.'
            : count + ' selected';
    }

    if (deleteHistoryForm) {
        document.addEventListener('change', event => {
            if (event.target.form === deleteHistoryForm && event.target.name === 'history_ids[]') {
                updateHistorySelection();
            }
        });

        deleteHistoryForm.addEventListener('submit', event => {
            const count = selectedHistoryCount();

            if (count === 0 || count > 500
                || !window.confirm('Permanently delete the ' + count + ' selected call record(s)?')) {
                event.preventDefault();
            }
        });

        updateHistorySelection();
    }

    function line(parent, value, tag = 'p') {
        const el = document.createElement(tag);
        el.textContent = value;
        parent.appendChild(el);
        return el;
    }
    async function loadHistory(state, url, append = false) {
        const {body: historyBody, more} = state;
        const version = ++state.version;
        more.hidden = true;
        if (!append) {
            historyBody.replaceChildren();
            updateHistorySelection();
        }
        historyBody.querySelectorAll(".cr-history-load-error").forEach(el => el.remove());
        state.retryAppend = true;
        const loading = line(historyBody, 'Loading call history…');
        try {
            const response = await fetch(url, {credentials:'same-origin', headers:{Accept:'application/json'}, cache:'no-store'});
            if (!response.ok) throw new Error('HTTP ' + response.status);
            const data = await response.json();
            if (version !== state.version) return;
            loading.remove();
            if (!append) line(historyBody, 'Total calls: ' + data.total, 'strong');
            for (const call of data.data) {
                const entry = document.createElement('article'); entry.className = 'cr-history-entry';
                const status = call.type === 'missed' ? 'MISSED CALL' : (call.status || '—').replaceAll('_',' ').toUpperCase();
                const title = document.createElement('div');
                title.className = 'cr-history-entry-title';
                entry.appendChild(title);
                if (showInlineHistoryCheckboxes) {
                    const label = document.createElement('label');
                    label.className = 'cr-history-select';
                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.name = 'history_ids[]';
                    checkbox.value = String(call.id);
                    checkbox.setAttribute('form', deleteHistoryForm.id);
                    checkbox.setAttribute('aria-label', 'Select call ' + call.id + ' for deletion');
                    label.appendChild(checkbox);
                    title.appendChild(label);
                }
                line(title, status + ' - ' + (call.date || '—'), 'strong');
                const sec = call.duration == null ? null : Math.max(0, Number(call.duration) || 0);
                const duration = sec === null ? '—' : [Math.floor(sec/3600), Math.floor(sec%3600/60), sec%60].map(n => String(n).padStart(2,'0')).join(':');
                line(entry, 'Employee: ' + call.employee + ' | Type: ' + (call.type || call.direction || 'CRM') + ' | Duration: ' + duration);
                line(entry, 'Remarks: ' + (call.remarks || 'No remarks')).className = 'cr-history-remarks';
                if (call.recording_url) {
                    const audio = document.createElement('audio'); audio.controls = true; audio.preload = 'none'; audio.src = call.recording_url;
                    audio.addEventListener('play', () => document.querySelectorAll('.cr-inline-history audio').forEach(other => {if(other !== audio) other.pause();}));
                    audio.addEventListener('error', () => {if(!entry.querySelector('.cr-audio-error')) line(entry,'Recording unavailable or unsupported by this browser.').className='cr-audio-error';});
                    entry.appendChild(audio);
                    const link = document.createElement('a'); link.href=call.recording_url; link.target='_blank'; link.rel='noopener'; link.textContent='Open recording'; entry.appendChild(link);
                } else line(entry, 'No recording available');
                historyBody.appendChild(entry);
            }
            state.nextUrl = data.next_page_url; more.hidden = !state.nextUrl;
            more.textContent = "Load older calls";
            updateHistorySelection();
        } catch (error) {
            if (version !== state.version) return;
            loading.textContent = 'Could not load history. ' + error.message;
            state.nextUrl = url; state.retryAppend = append; more.hidden = false; more.textContent = "Retry"; loading.classList.add("cr-history-load-error");
        }
    }
    async function loadFollowUps(state, url, append = false) {
        const version = ++state.version;
        state.more.hidden = true;

        if (!append) state.body.replaceChildren();
        state.body.querySelector('[data-followups-error]')?.remove();
        const loading = line(state.body, 'Loading feedbacks…');

        try {
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });
            if (!response.ok) throw new Error('HTTP ' + response.status);

            const page = await response.json();
            if (version !== state.version) return;
            loading.remove();

            if (!append && page.data.length === 0) {
                line(state.body, 'No feedbacks yet.');
            }

            for (const followUp of page.data) {
                const entry = document.createElement('article');
                entry.className = 'cr-history-entry';
                const status = (followUp.status || '—').replaceAll('_', ' ').toUpperCase();
                line(entry, status + ' - ' + (followUp.created_at || '—'), 'strong');
                if (followUp.created_by) line(entry, 'Added by: ' + followUp.created_by);
                if (followUp.assigned_to) line(entry, 'Assigned to: ' + followUp.assigned_to);
                if (followUp.scheduled_at) line(entry, 'Scheduled: ' + followUp.scheduled_at + ' IST');
                line(entry, followUp.notes || '—').className = 'cr-feedback-note';
                state.body.appendChild(entry);
            }

            state.nextUrl = page.next_page_url;
            state.append = true;
            state.more.textContent = 'Load older feedbacks';
            state.more.hidden = !state.nextUrl;
        } catch {
            if (version !== state.version) return;
            loading.textContent = 'Could not load feedbacks.';
            loading.dataset.followupsError = '';
            state.nextUrl = url;
            state.append = append;
            state.more.textContent = 'Retry';
            state.more.hidden = false;
        }
    }

    document.querySelectorAll('[data-history-url]').forEach(button => {
        const row = document.getElementById(button.getAttribute('aria-controls'));
        if (!row) return;
        const state = {body: row.querySelector('[data-history-body]'), more: row.querySelector('[data-history-more]'), version: 0, nextUrl: null, retryAppend: true};
        const label = button.querySelector('[data-history-label]');
        const followUpsSection = row.querySelector('[data-history-followups]');
        const followUps = followUpsSection ? {
            body: followUpsSection.querySelector('[data-followups-body]'),
            more: followUpsSection.querySelector('[data-followups-more]'),
            version: 0,
            nextUrl: null,
            append: false,
        } : null;
        const followUpsUrl = new URL(button.dataset.historyUrl, window.location.href);
        followUpsUrl.searchParams.set('followups_only', '1');

        function closeHistory() {
            if (followUps) {
                followUps.version++;
                followUps.body.replaceChildren();
                followUps.nextUrl = null;
                followUps.more.hidden = true;
            }
            state.version++;
            state.body.querySelectorAll('audio').forEach(audio => audio.pause());
            state.body.replaceChildren();
            updateHistorySelection();
            state.nextUrl = null;
            state.more.hidden = true;
            row.hidden = true;
            button.setAttribute('aria-expanded', 'false');
            label.textContent = 'View History';
        }
        button.addEventListener('click', () => {
            if (!row.hidden) { closeHistory(); return; }
            row.hidden = false;
            button.setAttribute('aria-expanded', 'true');
            label.textContent = 'Hide History';
            loadHistory(state, button.dataset.historyUrl);
            if (followUps) loadFollowUps(followUps, followUpsUrl);
        });
        row.querySelector('[data-history-close]').addEventListener('click', closeHistory);
        state.more.addEventListener('click', () => {
            if (state.nextUrl) loadHistory(state, state.nextUrl, state.retryAppend);
        });

        if (followUps) {
            button.addEventListener('calling-crm:refresh-followups', () => {
                loadFollowUps(followUps, followUpsUrl);
            });
            followUps.more.addEventListener('click', () => {
                if (followUps.nextUrl) loadFollowUps(followUps, followUps.nextUrl, followUps.append);
            });
        }
    });

    document.querySelector('.calling-report')?.addEventListener('calling-crm:feedback-saved', event => {
        document.querySelectorAll('[data-history-lead-id][aria-expanded="true"]').forEach(button => {
            if (button.dataset.historyLeadId === event.detail.leadId) {
                button.dispatchEvent(new Event('calling-crm:refresh-followups'));
            }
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



<script>
(() => {
    const init = () => {
        const table = document.querySelector('.calling-report .cr-scroll > .cr-table');
        const head = table?.tHead;
        if (!table || !head) return;

        const topbar = document.querySelector('#crmMain > header');
        const report = table.closest('.calling-report');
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