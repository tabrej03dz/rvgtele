@extends('layouts.crm')

@section('title', 'Frozen Renewal Leads')

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-xl font-bold text-slate-900">Frozen Renewal Leads</h1>
        <span class="text-sm text-slate-600">{{ number_format($leads->total()) }} frozen</span>
    </div>

    @if (session('success'))
        <div role="status" class="rounded-lg bg-green-50 p-3 text-sm text-green-800">
            {{ session('success') }}
        </div>
    @endif

    @if (session('error') || $errors->any())
        <div role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800">
            @if (session('error'))
                <p>{{ session('error') }}</p>
            @endif

            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <form method="GET" action="{{ route('frozen-renewal-leads.index') }}"
          class="flex flex-wrap items-end gap-2 rounded-xl border border-slate-200 bg-white p-3">
        <div class="min-w-48 flex-1">
            <label for="frozen-lead-search" class="mb-1 block text-sm font-medium text-slate-700">
                Search customer
            </label>
            <input id="frozen-lead-search" type="search" name="q" value="{{ $search }}"
                   placeholder="Name, business or mobile" maxlength="100"
                   class="w-full rounded-md border border-slate-300 px-3 py-2 text-sm">
        </div>

        <div class="w-36">
            <label for="frozen-per-page" class="mb-1 block text-sm font-medium text-slate-700">
                Records Per Page
            </label>
            <input id="frozen-per-page" type="number" name="per_page" min="1" max="{{ $maxPerPage }}"
                   step="1" value="{{ $perPage }}" required
                   class="w-full rounded-md border border-slate-300 px-3 py-2 text-sm">
        </div>

        <button type="submit" class="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white">
            Apply Filters
        </button>
        <a href="{{ route('frozen-renewal-leads.index') }}"
           class="rounded-md border border-slate-300 px-4 py-2 text-sm text-slate-700">
            Reset
        </a>
    </form>

    <form id="frozen-lead-form" method="POST" action="{{ route('frozen-renewal-leads.unfreeze') }}"
          class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        @csrf

        <div class="flex items-center justify-between gap-3 border-b border-slate-200 p-3">
            <p id="frozen-selection-count" aria-live="polite" class="text-sm text-slate-600">
                0 selected
            </p>
            <div class="flex flex-wrap items-center justify-end gap-2">
                <button id="frozen-unfreeze-button" type="submit" @disabled($leads->isEmpty())
                        class="rounded-md bg-emerald-700 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
                    Unfreeze Selected
                </button>
                <button id="frozen-delete-button" type="submit"
                        formaction="{{ route('frozen-renewal-leads.delete') }}" disabled
                        class="rounded-md bg-red-700 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
                    Delete Selected
                </button>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full whitespace-nowrap text-left text-sm">
                <thead class="bg-slate-50 text-slate-700">
                    <tr>
                        <th scope="col" class="px-4 py-3">
                            <input id="frozen-select-all" type="checkbox"
                                   aria-label="Select all frozen leads on this page" @disabled($leads->isEmpty())>
                        </th>
                        <th scope="col" class="px-4 py-3">Customer</th>
                        <th scope="col" class="px-4 py-3">Business</th>
                        <th scope="col" class="px-4 py-3">Mobile</th>
                        <th scope="col" class="px-4 py-3">Frozen On (IST)</th>
                        <th scope="col" class="px-4 py-3">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($leads as $lead)
                        <tr>
                            <td class="px-4 py-3">
                                <input type="checkbox" name="lead_ids[]" value="{{ $lead->id }}"
                                       data-deletable="{{ !$lead->is_renewed && $lead->local_deleted_at === null ? '1' : '0' }}"
                                       aria-label="Select lead {{ $lead->name ?: $lead->id }}">
                            </td>
                            <td class="px-4 py-3 font-medium text-slate-900">{{ $lead->name ?: '—' }}</td>
                            <td class="px-4 py-3">{{ $lead->business_name ?: '—' }}</td>
                            <td class="px-4 py-3">{{ $lead->phone ?: $lead->phone1 ?: $lead->change_number ?: '—' }}</td>
                            <td class="px-4 py-3">
                                {{ $lead->frozen_at->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A') }}
                            </td>
                            <td class="px-4 py-3">
                                @if (!$lead->is_renewed && $lead->local_deleted_at === null)
                                    <button type="submit" form="frozen-delete-lead-{{ $lead->id }}"
                                            class="rounded-md bg-red-700 px-3 py-1.5 text-xs font-medium text-white">
                                        Delete
                                    </button>
                                @else
                                    <span class="text-slate-400">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-8 text-center text-slate-500">
                                No frozen renewal leads found.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </form>

    {{-- Keep individual delete forms outside the bulk form. --}}
    @foreach ($leads as $lead)
        @if (!$lead->is_renewed && $lead->local_deleted_at === null)
            <form id="frozen-delete-lead-{{ $lead->id }}" method="POST"
                  action="{{ route('frozen-renewal-leads.delete') }}"
                  onsubmit="return window.confirm('Delete this frozen renewal lead? Its call history will be retained.');">
                @csrf
                <input type="hidden" name="lead_ids[]" value="{{ $lead->id }}">
            </form>
        @endif
    @endforeach

    <div class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-slate-600">
                Showing {{ number_format($leads->firstItem() ?? 0) }}
                to {{ number_format($leads->lastItem() ?? 0) }}
                of {{ number_format($leads->total()) }} frozen leads.
            </p>

            @if ($leads->hasPages())
                <form method="GET" action="{{ route('frozen-renewal-leads.index') }}"
                      class="flex flex-wrap items-center gap-2">
                    <input type="hidden" name="q" value="{{ $search }}">
                    <input type="hidden" name="per_page" value="{{ $perPage }}">
                    <label for="frozen-page-number" class="text-sm font-medium text-slate-700">
                        Go to page
                    </label>
                    <input id="frozen-page-number" name="page" type="number" min="1"
                           max="{{ $leads->lastPage() }}" step="1" value="{{ $leads->currentPage() }}"
                           required class="w-24 rounded-md border border-slate-300 px-3 py-2 text-sm">
                    <button type="submit" class="rounded-md bg-slate-900 px-3 py-2 text-sm text-white">
                        Go
                    </button>
                </form>
            @endif
        </div>

        {{ $leads->links() }}
    </div>
</div>

<script>
    (() => {
        const form = document.getElementById('frozen-lead-form');
        const selectAll = document.getElementById('frozen-select-all');
        const button = document.getElementById('frozen-unfreeze-button');
        const deleteButton = document.getElementById('frozen-delete-button');
        const countLabel = document.getElementById('frozen-selection-count');
        const rows = Array.from(form.querySelectorAll('input[name="lead_ids[]"]'));

        function updateSelection() {
            const selected = rows.filter(checkbox => checkbox.checked).length;
            countLabel.textContent = `${selected} selected`;
            button.disabled = selected === 0;
            deleteButton.disabled = !rows.some(checkbox => checkbox.checked && checkbox.dataset.deletable === '1');
            selectAll.checked = rows.length > 0 && selected === rows.length;
            selectAll.indeterminate = selected > 0 && selected < rows.length;
        }

        selectAll.addEventListener('change', () => {
            rows.forEach(checkbox => {
                checkbox.checked = selectAll.checked;
            });
            updateSelection();
        });

        rows.forEach(checkbox => checkbox.addEventListener('change', updateSelection));

        form.addEventListener('submit', event => {
            const selected = rows.filter(checkbox => checkbox.checked).length;

            if (event.submitter === deleteButton) {
                const eligible = rows.filter(checkbox => checkbox.checked && checkbox.dataset.deletable === '1').length;
                if (eligible === 0 || !window.confirm(`Delete ${eligible} eligible frozen lead(s)? Call history will be retained. Renewed leads will be skipped.`)) {
                    event.preventDefault();
                }
                return;
            }

            if (selected === 0 || !window.confirm(`Unfreeze ${selected} selected lead(s) and restart their assignment cycle?`)) {
                event.preventDefault();
            }
        });

        

        updateSelection();
    })();
</script>
@endsection
