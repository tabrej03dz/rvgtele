@extends($isDialed ? 'layouts.crm' : 'calling-crm.index')

@section('title', 'Calling CRM')

@section('content')
    @can('calling-crm.view')
        <nav aria-label="Calling CRM history" class="mx-auto mb-3 flex max-w-[1560px] flex-wrap gap-2">
            <a href="{{ route('calling-crm.index') }}"
                @if(!$isDialed) aria-current="page" @endif
                @class([
                    'rounded-lg border px-4 py-2 text-sm font-semibold',
                    'border-indigo-700 bg-indigo-700 text-white' => !$isDialed,
                    'border-slate-200 bg-white text-slate-700 hover:bg-slate-50' => $isDialed,
                ])>
                Lead Call History
            </a>
            <a href="{{ route('calling-crm.index', ['tab' => 'dialed']) }}"
                @if($isDialed) aria-current="page" @endif
                @class([
                    'rounded-lg border px-4 py-2 text-sm font-semibold',
                    'border-indigo-700 bg-indigo-700 text-white' => $isDialed,
                    'border-slate-200 bg-white text-slate-700 hover:bg-slate-50' => !$isDialed,
                ])>
                Dialed Call History
            </a>
        </nav>
    @endcan

    @if(!$isDialed)
        @parent
    @else
        @php
            $todayDate = $today->toDateString();

            $overviewSections = [
                ['Today · ' . $today->format('d M Y'), $todayCounts, ['from_date' => $todayDate, 'to_date' => $todayDate]],
                ['All Time', $totalCounts, []],
            ];

            $cards = [
                ['total', 'Total Calls', []],
                ['incoming', 'Incoming', ['direction' => 'incoming']],
                ['outgoing', 'Outgoing', ['direction' => 'outgoing']],
                ['missed', 'Missed', ['call_type' => 'missed']],
                ['without_lead', 'Without Lead', ['without_lead' => 1]],
            ];

            $indexUrl = route('calling-crm.index');
            $dialedUrl = route('calling-crm.index', ['tab' => 'dialed']);
            $fieldClass = 'mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm';
            $buttonClass = 'inline-flex items-center rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold hover:bg-slate-50';
            $label = static fn ($value) => filled($value)
                ? ucwords(str_replace('_', ' ', (string) $value))
                : '—';
        @endphp

        <div class="mx-auto max-w-[1560px] space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-xl font-bold text-slate-900">Dialed Call History</h1>
                <a href="{{ request()->fullUrl() }}" class="{{ $buttonClass }}">Refresh</a>
            </div>

            @foreach($overviewSections as [$heading, $counts, $dates])
                <section class="rounded-xl border border-slate-200 bg-white p-4">
                    <h2 class="mb-3 text-sm font-semibold text-slate-700">{{ $heading }}</h2>
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-5">
                        @foreach($cards as [$key, $caption, $params])
                            @php
                                $cardUrl = route('calling-crm.index', $cardFilters + $dates + $params);
                            @endphp
                            <a href="{{ $cardUrl }}#dialed-call-records"
                                class="rounded-lg border border-slate-200 bg-slate-50 p-3 hover:border-indigo-400 hover:bg-indigo-50">
                                <span class="block text-xs font-semibold text-slate-600">{{ $caption }}</span>
                                <strong class="block text-xl text-slate-900">{{ number_format($counts[$key]) }}</strong>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endforeach

            <section aria-labelledby="dialed-filters" class="rounded-xl border border-slate-200 bg-white p-4">
                <h2 id="dialed-filters" class="mb-3 font-semibold text-slate-900">Search &amp; Filters</h2>

                <form method="GET" action="{{ $indexUrl }}#dialed-call-records">
                    <input type="hidden" name="tab" value="dialed">

                    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        <label class="text-sm font-medium text-slate-700">
                            Search
                            <input type="search" name="search" maxlength="100"
                                placeholder="Mobile number or lead name"
                                value="{{ $filters['search'] ?? '' }}" class="{{ $fieldClass }}">
                        </label>

                        @if($canFilterEmployees)
                            <label class="text-sm font-medium text-slate-700">
                                Employee
                                <select name="user_id" class="{{ $fieldClass }}">
                                    <option value="">All employees</option>
                                    @foreach($employees as $employee)
                                        <option value="{{ $employee->id }}"
                                            @selected((string) ($filters['user_id'] ?? '') === (string) $employee->id)>
                                            {{ $employee->name }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>
                        @endif

                        <label class="text-sm font-medium text-slate-700">
                            Direction
                            <select name="direction" class="{{ $fieldClass }}">
                                <option value="">All directions</option>
                                @foreach($directions as $direction)
                                    <option value="{{ $direction }}" @selected(($filters['direction'] ?? '') === $direction)>
                                        {{ $label($direction) }}
                                    </option>
                                @endforeach
                            </select>
                        </label>

                        <label class="text-sm font-medium text-slate-700">
                            Call Type
                            <select name="call_type" class="{{ $fieldClass }}">
                                <option value="">All call types</option>
                                @foreach($callTypes as $type)
                                    <option value="{{ $type }}" @selected(($filters['call_type'] ?? '') === $type)>
                                        {{ $label($type) }}
                                    </option>
                                @endforeach
                            </select>
                        </label>

                        <label class="text-sm font-medium text-slate-700">
                            Call Status
                            <input type="text" name="call_status" maxlength="255"
                                placeholder="completed, demo_sent, missed"
                                value="{{ $filters['call_status'] ?? '' }}" class="{{ $fieldClass }}">
                        </label>

                        <label class="text-sm font-medium text-slate-700">
                            From Date (IST)
                            <input type="date" name="from_date"
                                value="{{ $filters['from_date'] ?? '' }}" class="{{ $fieldClass }}">
                        </label>

                        <label class="text-sm font-medium text-slate-700">
                            To Date (IST)
                            <input type="date" name="to_date"
                                value="{{ $filters['to_date'] ?? '' }}" class="{{ $fieldClass }}">
                        </label>

                        <label class="text-sm font-medium text-slate-700">
                            Records Per Page
                            <input type="number" name="per_page" min="1" max="{{ $maxPerPage }}" step="1"
                                value="{{ $filters['per_page'] }}" class="{{ $fieldClass }}">
                        </label>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center gap-2">
                        <label class="mr-2 inline-flex items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox" name="without_lead" value="1"
                                @checked(!empty($filters['without_lead']))>
                            Only calls without a lead
                        </label>

                        <button type="submit"
                            class="rounded-lg bg-indigo-700 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-800">
                            Apply Filters
                        </button>

                        <button type="submit" name="export_dialed" value="1" class="{{ $buttonClass }}">
                            Export XLSX
                        </button>

                        <a href="{{ $dialedUrl }}" class="{{ $buttonClass }}">Reset</a>
                    </div>
                </form>
            </section>

            <section id="dialed-call-records" aria-labelledby="dialed-records"
                class="scroll-mt-4 overflow-hidden rounded-xl border border-slate-200 bg-white">
                <header class="flex flex-wrap items-center justify-between gap-2 p-4">
                    <h2 id="dialed-records" class="font-semibold text-slate-900">Call Records</h2>
                    <span class="text-sm text-slate-600">
                        {{ number_format($histories->firstItem() ?? 0) }}–{{ number_format($histories->lastItem() ?? 0) }}
                        of {{ number_format($histories->total()) }}
                    </span>
                </header>

                <div class="overflow-x-auto" role="region" tabindex="0" aria-label="Dialed call records">
                    <table class="w-full min-w-[1050px] text-left text-sm">
                        <thead class="bg-slate-50 text-xs text-slate-700">
                            <tr>
                                @foreach(['#', 'Mobile', 'Lead', 'Employee', 'Direction', 'Call Type', 'Status', 'Duration', 'Date & Time (IST)', 'Remarks'] as $heading)
                                    <th scope="col" class="whitespace-nowrap px-3 py-2">{{ $heading }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($histories as $call)
                                @php
                                    $seconds = $call->call_duration;
                                    $duration = $seconds === null ? '—' : sprintf(
                                        '%02d:%02d:%02d',
                                        intdiv($seconds, 3600),
                                        intdiv($seconds % 3600, 60),
                                        $seconds % 60
                                    );
                                    $callAt = $call->call_at?->copy()->setTimezone($reportTimezone);
                                    $status = in_array($call->call_status, ['not_answer', 'no_answer'], true)
                                        ? 'Not Answered'
                                        : $label($call->call_status);
                                @endphp
                                <tr class="border-t border-slate-100 text-slate-800">
                                    <td class="px-3 py-2">{{ $histories->firstItem() + $loop->index }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 font-semibold">{{ $call->mobile }}</td>
                                    <td class="px-3 py-2">
                                        @if($call->lead_id === null)
                                            <span class="text-amber-800">No Lead</span>
                                        @else
                                            {{ $call->lead?->name ?? 'Lead unavailable' }}
                                            <span class="block text-xs text-slate-500">ID {{ $call->lead_id }}</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2">{{ $call->user?->name ?? '—' }}</td>
                                    <td class="px-3 py-2">{{ $label($call->direction) }}</td>
                                    <td class="px-3 py-2">{{ $label($call->call_type) }}</td>
                                    <td class="px-3 py-2">{{ $status }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $duration }}</td>
                                    <td class="whitespace-nowrap px-3 py-2">
                                        @if($callAt)
                                            <time datetime="{{ $callAt->toIso8601String() }}">
                                                {{ $callAt->format('d M Y, h:i A') }}
                                            </time>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="px-3 py-2" title="{{ $call->remarks }}">
                                        {{ \Illuminate\Support\Str::limit($call->remarks ?: '—', 60) }}
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="10" class="px-4 py-8 text-center text-slate-600">
                                        No dialed calls match these filters.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if($histories->hasPages())
                    <div class="border-t border-slate-100 p-3">
                        {{ $histories->onEachSide(1)->links() }}
                    </div>
                @endif
            </section>
        </div>
    @endif
@endsection