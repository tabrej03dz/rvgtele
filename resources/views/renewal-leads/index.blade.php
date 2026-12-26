@extends('layouts.crm')

@section('title', $canAssign ? 'Renewal Leads' : 'My Assigned Renewal Leads')

@section('content')

<div class="space-y-3">

    <h1 class="text-xl font-bold text-slate-900">
        {{ $canAssign ? 'Renewal Leads' : 'My Assigned Renewal Leads' }}
    </h1>

    @if(session('success'))

        <div class="rounded-lg bg-green-50 p-3 text-sm text-green-700">
            {{ session('success') }}
        </div>

    @endif

    @if(session('error'))

        <div class="rounded-lg bg-red-50 p-3 text-sm text-red-700">
            {{ session('error') }}
        </div>

    @endif

    @if($errors->any())

        <div class="rounded-lg bg-red-50 p-3 text-sm text-red-700">

            @foreach($errors->all() as $error)

                <div>{{ $error }}</div>

            @endforeach

        </div>

    @endif



    {{-- Call status tabs: counts respect all other active filters. --}}
    <div class="flex flex-wrap gap-2 rounded-xl border bg-white p-3">
        @foreach($callStatusTabs as $status => $label)
            @php
                $status = (string) $status;
                $isActive = $callStatusFilter === $status;
                $tabQuery = $filterQuery;
                unset($tabQuery['call_status']);
                if ($status !== '') {
                    $tabQuery['call_status'] = $status;
                }
                $count = $status === ''
                    ? $allCallStatusCount
                    : (int) $callStatusCounts->get($status, 0);
            @endphp

            <a href="{{ route('renewal-leads.index', $tabQuery) }}"
                @if($isActive) aria-current="page" @endif
                class="inline-flex items-center gap-2 rounded-lg border px-3 py-2 text-sm font-medium
                    {{ $isActive ? 'border-blue-600 bg-blue-600 text-white' : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100' }}">
                {{ $label }}
                <span class="rounded-full px-2 py-0.5 text-xs font-semibold
                    {{ $isActive ? 'bg-white/20 text-white' : 'bg-slate-200 text-slate-800' }}">
                    {{ number_format($count) }}
                </span>
            </a>
        @endforeach
    </div>

    {{-- Filters --}}

    <form
        method="GET"
        action="{{ route('renewal-leads.index') }}"
        class="flex flex-wrap items-end gap-2 rounded-xl border bg-white p-3"
    >

        <input type="hidden" name="call_status" value="{{ $callStatusFilter }}">

        <div class="flex-1 min-w-48">

            <label class="block text-xs text-slate-500">
                Search customer
            </label>

            <input
                type="search"
                name="q"
                value="{{ $search }}"
                placeholder="Name, business or mobile"
                class="w-full rounded-md border px-3 py-2 text-sm"
            >

        </div>

        <div>

            <label class="block text-xs text-slate-500">
                Package
            </label>

            <select
                name="package"
                class="rounded-md border px-3 py-2 text-sm"
            >

                <option value="">
                    All Packages
                </option>

                <option
                    value="expiring_soon"
                    @selected($packageFilter === 'expiring_soon')
                >
                    Expiring in 30 days
                </option>

            </select>

        </div>

        <div>
            <label class="block text-xs text-slate-500">
                Customer Status
            </label>
            <select name="customer_status"
                class="rounded-md border px-3 py-2 text-sm">
                <option value="" @selected($customerStatusFilter === '')>All Statuses</option>
                <option value="active" @selected($customerStatusFilter === 'active')>Active</option>
                <option value="inactive" @selected($customerStatusFilter === 'inactive')>Inactive</option>
            </select>
        </div>

        @if($canAssign)

            <div>

                <label class="block text-xs text-slate-500">
                    Assignment
                </label>

                <select
                    name="assignment"
                    class="rounded-md border px-3 py-2 text-sm"
                >

                    <option value="">
                        All Leads
                    </option>

                    <option
                        value="assigned"
                        @selected(request('assignment') === 'assigned')
                    >
                        Assigned
                    </option>

                    <option
                        value="unassigned"
                        @selected(request('assignment') === 'unassigned')
                    >
                        Unassigned
                    </option>

                </select>

            </div>

            <div>

                <label class="block text-xs text-slate-500">
                    Employee
                </label>

                <select
                    name="employee_id"
                    class="rounded-md border px-3 py-2 text-sm"
                >

                    <option value="">
                        All Employees
                    </option>

                    @foreach($employees as $employee)

                        <option
                            value="{{ $employee->id }}"
                            @selected(request('employee_id') == $employee->id)
                        >

                            {{ $employee->name }}

                        </option>

                    @endforeach

                </select>

            </div>

        @endif

        <div>
            <label for="renewal-per-page" class="block text-xs text-slate-500">
                Records per page (1–{{ $maxPerPage }})
            </label>
            <input id="renewal-per-page"
                type="number"
                name="per_page"
                min="1"
                max="{{ $maxPerPage }}"
                step="1"
                required
                value="{{ $perPage }}"
                class="w-32 rounded-md border px-3 py-2 text-sm">
        </div>

        <button
            class="rounded-md bg-slate-900 px-4 py-2 text-sm text-white"
        >
            Filter
        </button>

        <a
            href="{{ route('renewal-leads.index', ['per_page' => $perPage]) }}"
            class="px-3 py-2 text-sm text-slate-600"
        >
            Clear
        </a>

    </form>


    {{-- Bulk Assignment --}}

    @if($canAssign || $canDelete)

        <form
            id="renewal-bulk-form"
            method="POST"
            action="{{ route($canAssign ? 'renewal-leads.bulk-assign' : 'renewal-leads.delete') }}"
            class="flex flex-wrap items-center gap-3 rounded-lg border bg-white p-3"
        >

            @csrf

            <span
                id="renewal-selected-count"
                class="text-sm font-medium text-slate-600"
            >
                0 Selected
            </span>

            @if($canAssign)
            <select
                name="assigned_to"
                required
                class="rounded-md border px-3 py-2 text-sm"
            >

                <option value="">
                    Select Employee
                </option>

                @foreach($assignableEmployees as $employee)

                    <option value="{{ $employee->id }}">
                        {{ $employee->name }}
                    </option>

                @endforeach

            </select>

            <button
                type="submit"
                id="renewal-bulk-button"
                disabled
                class="rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
            >
                Assign Selected
            </button>

            <button type="submit"
                name="reset_action" value="pending"
                formaction="{{ route('renewal-leads.reset-pending') }}"
                formnovalidate
                disabled
                class="renewal-bulk-reset rounded-md bg-amber-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
                Set Pending Selected
            </button>

            <button type="submit"
                name="reset_action" value="unassign_pending"
                formaction="{{ route('renewal-leads.reset-pending') }}"
                formnovalidate
                disabled
                class="renewal-bulk-reset rounded-md bg-red-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
                Unassign &amp; Pending Selected
            </button>
            @endif

            @if($canDelete)
                <button type="submit"
                    name="delete_action" value="delete"
                    formaction="{{ route('renewal-leads.delete') }}"
                    formnovalidate
                    disabled
                    class="renewal-bulk-delete rounded-md bg-red-700 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
                    Delete Selected
                </button>
            @endif

        </form>

    @endif


    {{-- Renewal Leads Table --}}

    <div class="overflow-x-auto rounded-xl border bg-white">

        <table class="w-full whitespace-nowrap text-left text-xs">

            <thead class="bg-slate-50 text-slate-600">

                <tr>

                    @if($canAssign || $canDelete)

                        <th class="px-3 py-3">

                            <input
                                type="checkbox"
                                id="renewal-select-all"
                            >

                        </th>

                    @endif

                    <th class="px-3 py-3">Customer</th>

                    <th class="px-3 py-3">Phone</th>

                    <th class="px-3 py-3">City</th>

                    <th class="px-3 py-3">Customer Status</th>

                    <th class="px-3 py-3">Packages</th>

                    <th class="px-3 py-3">Assigned To</th>

                    <th class="px-3 py-3">Call Status</th>

                    <th class="px-3 py-3">Action</th>

                </tr>

            </thead>

            <tbody class="divide-y divide-slate-100">

                @forelse($leads as $lead)

                    <tr class="hover:bg-slate-50">

                        @if($canAssign || $canDelete)

                            <td class="px-3 py-2">

                                <input
                                    type="checkbox"
                                    name="lead_ids[]"
                                    value="{{ $lead->id }}"
                                    form="renewal-bulk-form"
                                    class="renewal-checkbox"
                                    data-deletable="{{ $lead->canBeDeletedBy(auth()->user()) ? '1' : '0' }}"
                                >

                            </td>

                        @endif

                        <td class="px-3 py-2">

                            <div class="font-semibold text-slate-900">

                                {{ $lead->business_name ?: $lead->name }}

                            </div>

                            <div class="text-slate-500">

                                {{ $lead->name }}

                            </div>

                            <div class="text-slate-400">

                                ID: {{ $lead->id }}

                            </div>

                        </td>

                        <td class="px-3 py-2">

                            {{ $lead->phone ?: '—' }}

                        </td>

                        <td class="px-3 py-2">

                            {{ $lead->city ?: '—' }}

                        </td>

                        <td class="px-3 py-2">

                            {{ match ((string) $lead->customer_status) {

                                '1' => 'Active',

                                '0', 'inactive' => 'Inactive',

                                'new' => 'New',

                                default => $lead->customer_status ?: '—',

                            } }}

                        </td>

                        <td class="px-3 py-2">

                            {{ $lead->packages_count }}

                        </td>

                        <td class="px-3 py-2">

                            {{ $lead->assignedUser?->name ?? 'Unassigned' }}

                        </td>

                        <td class="px-3 py-2">

                            <span class="rounded bg-slate-100 px-2 py-1 font-medium">

                                {{ $callStatusTabs[$lead->status_key] ?? ucwords(str_replace('_', ' ', $lead->status_key)) }}

                            </span>

                            <div class="mt-1 text-slate-400">

                                {{ $lead->call_histories_count }} Calls

                            </div>

                        </td>

                        <td class="px-3 py-2">

                            <div class="flex items-center gap-2">

                                <a
                                    href="{{ route('renewal-leads.show', $lead->id) }}"
                                    class="font-medium text-blue-700"
                                >
                                    View Packages
                                </a>

                                <button
                                    type="button"
                                    data-id="{{ $lead->id }}"
                                    data-url="{{ route('renewal-leads.history', $lead->id) }}"
                                    onclick="toggleRenewalHistory(this)"
                                    aria-expanded="false"
                                    class="rounded border px-2 py-1.5 font-medium text-slate-700"
                                >
                                    View History
                                </button>

                                @if($canAssign && !$lead->is_renewed)
                                    @if($lead->call_status !== 'pending' || $lead->release_at || $lead->demo_activity_at)
                                        <form method="POST"
                                            action="{{ route('renewal-leads.reset-pending') }}"
                                            onsubmit="return confirm('Set this renewal lead to Pending and keep its assignment?');">
                                            @csrf
                                            <input type="hidden" name="lead_ids[]" value="{{ $lead->id }}">
                                            <input type="hidden" name="reset_action" value="pending">
                                            <button type="submit"
                                                class="rounded bg-amber-50 px-2 py-1.5 font-medium text-amber-800 hover:bg-amber-100">
                                                Set Pending
                                            </button>
                                        </form>
                                    @endif

                                    @if($lead->assigned_to || $lead->call_status !== 'pending' || $lead->release_at || $lead->demo_activity_at)
                                        <form method="POST"
                                            action="{{ route('renewal-leads.reset-pending') }}"
                                            onsubmit="return confirm('Unassign this renewal lead and set its status to Pending?');">
                                            @csrf
                                            <input type="hidden" name="lead_ids[]" value="{{ $lead->id }}">
                                            <input type="hidden" name="reset_action" value="unassign_pending">
                                            <button type="submit"
                                                class="rounded bg-red-50 px-2 py-1.5 font-medium text-red-700 hover:bg-red-100">
                                                Unassign &amp; Pending
                                            </button>
                                        </form>
                                    @endif
                                @endif

                                @if($lead->canBeDeletedBy(auth()->user()))
                                    <form method="POST"
                                        action="{{ route('renewal-leads.delete') }}"
                                        onsubmit="return confirm('Delete this renewal lead from the active list? Its call history will be retained.');">
                                        @csrf
                                        <input type="hidden" name="lead_ids[]" value="{{ $lead->id }}">
                                        <button type="submit"
                                            class="rounded bg-red-700 px-2 py-1.5 font-medium text-white hover:bg-red-800">
                                            Delete
                                        </button>
                                    </form>
                                @endif
                            </div>

                        </td>

                    </tr>


                    {{-- Expandable Call History --}}

                    <tr
                        id="renewal-history-{{ $lead->id }}"
                        class="hidden bg-slate-50"
                    >

                        <td
                            colspan="{{ ($canAssign || $canDelete) ? 9 : 8 }}"
                            class="p-3"
                        >

                            <div
                                id="renewal-content-{{ $lead->id }}"
                                class="space-y-2"
                            ></div>

                        </td>

                    </tr>

                @empty

                    <tr>

                        <td
                            colspan="{{ ($canAssign || $canDelete) ? 9 : 8 }}"
                            class="p-10 text-center text-slate-500"
                        >

                            No renewal leads found.

                        </td>

                    </tr>

                @endforelse

            </tbody>

        </table>

    </div>

    <div class="space-y-2">
        <div class="text-sm text-slate-600">
            Showing {{ number_format($leads->firstItem() ?? 0) }}–{{ number_format($leads->lastItem() ?? 0) }}
            of {{ number_format($leads->total()) }} renewal leads
        </div>
        {{ $leads->links() }}
    </div>

</div>


<script>

const selectAll = document.getElementById('renewal-select-all');

const checkboxes = Array.from(
    document.querySelectorAll('.renewal-checkbox')
);

const bulkButton = document.getElementById('renewal-bulk-button');
const bulkResetButtons = document.querySelectorAll('.renewal-bulk-reset');
const bulkDeleteButton = document.querySelector('.renewal-bulk-delete');

function updateRenewalSelectedCount() {

    const count = checkboxes.filter(
        checkbox => checkbox.checked
    ).length;

    const counter = document.getElementById(
        'renewal-selected-count'
    );

    if (counter) {

        counter.textContent = count + ' Selected';
    }

    if (bulkButton) {

        bulkButton.disabled = count === 0;
    }

    bulkResetButtons.forEach(button => {
        button.disabled = count === 0;
    });

    if (bulkDeleteButton) {
        bulkDeleteButton.disabled = !checkboxes.some(
            checkbox => checkbox.checked && checkbox.dataset.deletable === '1'
        );
    }

    if (selectAll) {

        selectAll.checked =
            count > 0 && count === checkboxes.length;

        selectAll.indeterminate =
            count > 0 && count < checkboxes.length;
    }
}

if (selectAll) {

    selectAll.addEventListener('change', function () {

        checkboxes.forEach(checkbox => {

            checkbox.checked = selectAll.checked;
        });

        updateRenewalSelectedCount();
    });
}

checkboxes.forEach(checkbox => {

    checkbox.addEventListener(
        'change',
        updateRenewalSelectedCount
    );
});

const bulkForm = document.getElementById('renewal-bulk-form');

if (bulkForm) {

    bulkForm.addEventListener('submit', function (event) {

        if (!checkboxes.some(item => item.checked)) {

            event.preventDefault();

            return;
        }

        const action = event.submitter?.value;
        const message = action === 'delete'
            ? 'Delete selected eligible renewal leads from the active list? Call history will be retained. Renewed leads will be skipped.'
            : action === 'pending'
                ? 'Set selected renewal leads to Pending and keep their assignments?'
                : action === 'unassign_pending'
                    ? 'Unassign selected renewal leads and set their status to Pending?'
                    : 'Assign selected renewal leads?';

        if (!confirm(message)) {
            event.preventDefault();
        }
    });
}


function toggleRenewalHistory(button) {

    const id = button.dataset.id;

    const row = document.getElementById(
        'renewal-history-' + id
    );

    const content = document.getElementById(
        'renewal-content-' + id
    );

    if (!row.classList.contains('hidden')) {

        row.classList.add('hidden');

        button.textContent = 'View History';

        button.setAttribute('aria-expanded', 'false');

        row.querySelectorAll('audio').forEach(audio => {

            audio.pause();
        });

        return;
    }

    row.classList.remove('hidden');

    button.textContent = 'Hide History';

    button.setAttribute('aria-expanded', 'true');

    loadRenewalHistory(button.dataset.url, content);
}


async function loadRenewalHistory(
    url,
    container,
    append = false
) {

    const requestId = String(
        Number(container.dataset.requestId || 0) + 1
    );

    container.dataset.requestId = requestId;

    if (!append) {

        container.querySelectorAll('audio').forEach(audio => {

            audio.pause();
        });

        container.textContent = 'Loading history...';
    }

    try {

        const response = await fetch(url, {

            credentials: 'same-origin',

            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }

        });

        if (!response.ok) {

            throw new Error('Unable to load history.');
        }

        const result = await response.json();

        if (container.dataset.requestId !== requestId) {

            return;
        }

        if (!append) {

            container.replaceChildren();

            const heading = document.createElement('div');

            heading.className =
                'font-semibold text-sm text-slate-700';

            heading.textContent =
                'Renewal Call History — '
                + (result.total || 0)
                + ' Calls';

            container.appendChild(heading);
        }

        container.querySelector('.renewal-more')?.remove();

        if (!result.data || !result.data.length) {

            if (!append) {

                container.textContent =
                    'No renewal call history available.';
            }

            return;
        }

        result.data.forEach(call => {

            const card = document.createElement('div');

            card.className =
                'rounded-lg border bg-white px-3 py-2';

            const header = document.createElement('div');

            header.className =
                'flex flex-wrap items-center justify-between gap-2';

            const status = document.createElement('span');

            const value = String(
                call.call_status || 'completed'
            );

            status.textContent =
                value.replaceAll('_', ' ').toUpperCase();

            status.className =
                'rounded px-2 py-1 text-xs font-semibold';

            if (
                call.call_type === 'missed'
                || value === 'missed'
            ) {

                status.textContent = 'MISSED CALL';

                status.classList.add(
                    'bg-red-100',
                    'text-red-700'
                );

            } else if (value === 'demo_sent') {

                status.classList.add(
                    'bg-green-100',
                    'text-green-700'
                );

            } else {

                status.classList.add(
                    'bg-slate-100',
                    'text-slate-700'
                );
            }

            const date = document.createElement('span');

            date.className = 'text-xs text-slate-500';

            date.textContent = call.date || '—';

            header.append(status, date);

            card.appendChild(header);

            const details = document.createElement('div');

            details.className =
                'mt-2 whitespace-normal text-xs text-slate-600';

            const seconds = Number(call.duration || 0);

            const duration = [
                Math.floor(seconds / 3600),
                Math.floor((seconds % 3600) / 60),
                seconds % 60
            ].map(value =>
                String(value).padStart(2, '0')
            ).join(':');

            details.textContent =

                'Employee: ' + (call.employee || 'Unknown')

                + ' | Mobile: ' + (call.mobile || '—')

                + ' | Type: ' + (
                    call.call_type
                    || call.direction
                    || '—'
                )

                + ' | Duration: ' + duration;

            card.appendChild(details);

            if (call.remarks) {

                const remarks = document.createElement('div');

                remarks.className =
                    'mt-2 whitespace-pre-wrap text-xs text-slate-600';

                remarks.textContent =
                    'Remarks: ' + call.remarks;

                card.appendChild(remarks);
            }

            if (call.recording_url) {

                const audio = document.createElement('audio');

                audio.controls = true;

                audio.preload = 'none';

                audio.src = call.recording_url;

                audio.className = 'mt-2 h-9 w-full max-w-sm';

                audio.addEventListener('play', function () {

                    document.querySelectorAll('audio')
                        .forEach(other => {

                            if (other !== audio) {

                                other.pause();
                            }
                        });
                });

                card.appendChild(audio);

            } else {

                const message = document.createElement('div');

                message.className =
                    'mt-2 text-xs text-slate-400';

                message.textContent =
                    'No recording available';

                card.appendChild(message);
            }

            container.appendChild(card);
        });

        if (result.next_page_url) {

            const more = document.createElement('button');

            more.type = 'button';

            more.className =
                'renewal-more rounded border bg-white px-3 py-2 text-xs';

            more.textContent = 'Load Older Calls';

            more.onclick = function () {

                more.disabled = true;

                loadRenewalHistory(
                    result.next_page_url,
                    container,
                    true
                ).finally(() => {

                    more.disabled = false;
                });
            };

            container.appendChild(more);
        }

    } catch (error) {

        if (container.dataset.requestId !== requestId) {

            return;
        }

        const message = document.createElement('div');

        message.className = 'text-sm text-red-600';

        message.textContent = error.message;

        if (!append) {

            container.replaceChildren();
        }

        container.appendChild(message);
    }
}

</script>

@endsection