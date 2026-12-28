@extends('layouts.crm')

@section('title', 'Dashboard | TeleCRM')

@section('content')
<div class="mx-auto w-full max-w-screen-2xl space-y-5 pb-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold text-slate-900">Dashboard</h1>
            <p class="mt-1 text-sm text-slate-500">{{ $reportDate }} · IST</p>
        </div>
        <a href="{{ route('dashboard', [], false) }}"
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
        @include('partials.dashboard-sections')
    </div>
</div>
    <script>
        (() => {
            const target = document.getElementById('dashboard-sections');
            const panels = Array.from(target.querySelectorAll('[data-activity]'));
            const statsPanels = Array.from(target.querySelectorAll('[data-dashboard-stats]'));

            // Use the actual browser URL. This also works behind SSL proxies,
            // without accidentally generating an HTTP AJAX URL on HTTPS pages.
            function endpoint(flag) {
                const url = new URL(window.location.href);
                url.search = '';
                url.hash = '';
                url.searchParams.set(flag, '1');
                return url.toString();
            }

            async function request(url, accept, timeoutMs, parse) {
                const controller = new AbortController();
                const timeout = window.setTimeout(() => controller.abort(), timeoutMs);
                try {
                    const response = await fetch(url, {
                        cache: 'no-store',
                        credentials: 'same-origin',
                        headers: { Accept: accept },
                        signal: controller.signal,
                    });
                    if (!response.ok || response.redirected) {
                        throw new Error('Dashboard request failed.');
                    }
                    return await parse(response);
                } finally {
                    window.clearTimeout(timeout);
                }
            }

            function markActivityError(panel) {
                panel.querySelector('[data-activity-loading]').hidden = true;
                panel.querySelector('[data-activity-stale]').hidden = false;
            }

            async function refreshActivity() {
                try {
                    const activity = await request(
                        endpoint('activity_only'), 'application/json', 30000,
                        response => response.json()
                    );

                    for (const panel of panels) {
                        const callers = activity[panel.dataset.activity];
                        const stale = panel.querySelector('[data-activity-stale]');

                        if (!Array.isArray(callers)) {
                            markActivityError(panel);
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
                        panel.querySelector('[data-activity-loading]').hidden = true;
                        stale.hidden = true;
                    }
                } catch {
                    for (const panel of panels) {
                        markActivityError(panel);
                    }
                } finally {
                    window.setTimeout(refreshActivity, 30000);
                }
            }

            async function loadStats() {
                try {
                    const html = await request(
                        endpoint('stats_only'), 'text/html', 60000,
                        response => response.text()
                    );
                    const fragment = new DOMParser().parseFromString(html, 'text/html');
                    const incoming = new Map(
                        Array.from(fragment.querySelectorAll('[data-dashboard-stats]'))
                            .map(panel => [panel.dataset.dashboardStats, panel])
                    );

                    // Replace just the metric cards, never the running idle panels.
                    for (const panel of statsPanels) {
                        const replacement = incoming.get(panel.dataset.dashboardStats);
                        if (replacement) {
                            panel.replaceChildren(...Array.from(replacement.childNodes));
                        } else {
                            panel.textContent = 'Statistics could not load. Please use Refresh stats to retry.';
                        }
                    }
                } catch {
                    for (const panel of statsPanels) {
                        panel.textContent = 'Statistics could not load. Please use Refresh stats to retry.';
                    }
                }
            }

            if (panels.length) refreshActivity();
            if (statsPanels.length) loadStats();
        })();
    </script>
@endsection
