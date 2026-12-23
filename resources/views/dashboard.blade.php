@extends('layouts.crm')

@section('title', 'Dashboard | TeleCRM')

@section('content')
<div class="mx-auto w-full max-w-screen-2xl space-y-5 pb-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold text-slate-900">Dashboard</h1>
            <p class="mt-1 text-sm text-slate-500">{{ $reportDate }} · IST</p>
        </div>
        <a href="{{ route('dashboard') }}"
           class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
            Refresh stats
        </a>
    </header>

    @if ($renewalSetupRequired)
        <p class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            Set <code>POSTIMAGE_RENEWALS_COMPANY_ID</code> to display renewal statistics for the configured company.
        </p>
    @endif

    <div class="grid gap-5 xl:grid-cols-2">
        @forelse ($sections as $key => $section)
            <section aria-labelledby="dashboard-{{ $key }}" class="min-w-0 space-y-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 id="dashboard-{{ $key }}" class="text-lg font-semibold text-slate-900">
                            {{ $section['title'] }}
                        </h2>
                        @if ($section['scope'])
                            <p class="mt-1 text-xs text-slate-500">{{ $section['scope'] }}</p>
                        @endif
                    </div>
                    @if ($section['links'])
                        <div class="flex flex-wrap gap-2">
                            @foreach ($section['links'] as $label => $url)
                                <a href="{{ $url }}"
                                   class="rounded-lg bg-slate-100 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-200">
                                    {{ $label }}
                                </a>
                            @endforeach
                        </div>
                    @endif
                </div>

                @isset ($activity[$key])
                    <div data-activity="{{ $key }}" class="rounded-xl border border-amber-200 bg-amber-50 p-3 sm:p-4">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="text-sm font-semibold text-amber-950">No call logged in last 10 min</h3>
                            <span data-activity-count aria-label="Working employees without a recent call"
                                  class="rounded-full bg-amber-200 px-2.5 py-1 text-xs font-semibold text-amber-950">
                                {{ count(array_filter($activity[$key], fn ($caller) => $caller['status'] === 'working')) }}
                            </span>
                        </div>
                        <p class="mt-1 text-xs text-amber-900">Count includes working employees only.</p>
                        <p data-activity-empty @if ($activity[$key]) hidden @endif class="mt-2 text-sm text-amber-900">
                            No employees without a recent call.
                        </p>
                        <ul data-activity-list class="mt-2 max-h-48 space-y-1 overflow-y-auto">
                            @foreach ($activity[$key] as $caller)
                                <li class="flex items-start justify-between gap-3 rounded-lg bg-white/70 px-3 py-2 text-sm">
                                    <span class="min-w-0 break-words font-medium text-slate-900">{{ $caller['name'] }}</span>
                                    <span @class([
                                        'shrink-0 rounded-md px-2 py-1 text-right text-xs font-medium',
                                        'bg-amber-100 text-amber-900' => $caller['status'] === 'working',
                                        'bg-slate-200 text-slate-700' => $caller['status'] === 'off',
                                        'bg-red-50 text-red-700' => $caller['status'] === 'unknown',
                                    ])>{{ $caller['duration'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <p data-activity-stale hidden class="mt-2 text-xs text-amber-900">Refresh paused. Showing the last available result.</p>
                    </div>
                @endisset

                <dl class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                    @foreach ($section['metrics'] as $label => $count)
                        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                            <dt class="text-xs font-medium text-slate-600 sm:text-sm">{{ $label }}</dt>
                            <dd class="mt-1 text-xl font-semibold tabular-nums text-slate-900">{{ number_format($count) }}</dd>
                        </div>
                    @endforeach
                </dl>

                @if ($section['queue'])
                    <div class="space-y-2">
                        <h3 class="text-sm font-semibold text-slate-900">Pending renewal categories</h3>
                        <dl class="grid grid-cols-2 gap-2">
                            @foreach ($section['queue'] as $label => $count)
                                <div class="rounded-lg border border-emerald-100 bg-emerald-50 p-3">
                                    <dt class="text-xs font-medium text-emerald-900 sm:text-sm">{{ $label }}</dt>
                                    <dd class="mt-1 text-lg font-semibold tabular-nums text-emerald-950">{{ number_format($count) }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                @endif
            </section>
        @empty
            <p class="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600">
                Lead statistics are unavailable for this workspace.
            </p>
        @endforelse
    </div>
</div>

@if ($activity)
    <script>
        (() => {
            const panels = document.querySelectorAll('[data-activity]');
            const activityUrl = {{ \Illuminate\Support\Js::from(route('dashboard', ['activity_only' => 1])) }};

            async function refreshActivity() {
                try {
                    const response = await fetch(activityUrl, {
                        cache: 'no-store',
                        headers: { Accept: 'application/json' },
                        signal: AbortSignal.timeout(10000),
                    });

                    if (!response.ok) {
                        throw new Error('Dashboard activity refresh failed.');
                    }

                    const activity = await response.json();

                    for (const panel of panels) {
                        const callers = activity[panel.dataset.activity];
                        const stale = panel.querySelector('[data-activity-stale]');

                        if (!Array.isArray(callers)) {
                            stale.hidden = false;
                            continue;
                        }

                        const rows = callers.map(({ name, duration, status }) => {
                            const row = document.createElement('li');
                            row.className = 'flex items-start justify-between gap-3 rounded-lg bg-white/70 px-3 py-2 text-sm';

                            const employee = document.createElement('span');
                            employee.className = 'min-w-0 break-words font-medium text-slate-900';
                            employee.textContent = name;

                            const time = document.createElement('span');
                            const badgeClasses = {
                                working: 'bg-amber-100 text-amber-900',
                                off: 'bg-slate-200 text-slate-700',
                                unknown: 'bg-red-50 text-red-700',
                            };
                            time.className = 'shrink-0 rounded-md px-2 py-1 text-right text-xs font-medium '
                                + (badgeClasses[status] || badgeClasses.unknown);
                            time.textContent = duration;

                            row.append(employee, time);
                            return row;
                        });

                        panel.querySelector('[data-activity-list]').replaceChildren(...rows);
                        panel.querySelector('[data-activity-count]').textContent =
                            callers.filter(caller => caller.status === 'working').length;
                        panel.querySelector('[data-activity-empty]').hidden = callers.length > 0;
                        stale.hidden = true;
                    }
                } catch {
                    for (const panel of panels) {
                        panel.querySelector('[data-activity-stale]').hidden = false;
                    }
                } finally {
                    window.setTimeout(refreshActivity, 30000);
                }
            }

            window.setTimeout(refreshActivity, 30000);
        })();
    </script>
@endif
@endsection
