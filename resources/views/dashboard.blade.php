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

    <div id="dashboard-sections" aria-live="polite" class="text-sm text-slate-600">
        Loading dashboard statistics…
    </div>
</div>
    <script>
        (() => {
            const target = document.getElementById('dashboard-sections');
            const statsUrl = {{ \Illuminate\Support\Js::from(route('dashboard', ['stats_only' => 1])) }};
            let panels = [];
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

            async function loadStats() {
                try {
                    const response = await fetch(statsUrl, {cache: 'no-store', signal: AbortSignal.timeout(60000)});
                    if (!response.ok || response.redirected) throw new Error('Stats failed');
                    target.innerHTML = await response.text();
                    panels = target.querySelectorAll('[data-activity]');
                    if (panels.length) refreshActivity();
                } catch {
                    target.textContent = 'Statistics could not load. Please use Refresh stats to retry.';
                }
            }
            loadStats();
        })();
    </script>
@endsection
