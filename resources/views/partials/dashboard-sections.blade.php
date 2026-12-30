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
                                —
                            </span>
                        </div>
                        <p class="mt-1 text-xs text-amber-900">Count includes working employees only.</p>
                        <p data-activity-loading class="mt-2 text-sm text-amber-900">Checking call history and HRMS attendance…</p>
                        <p data-activity-empty hidden class="mt-2 text-sm text-amber-900">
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
                        <p data-activity-stale hidden class="mt-2 text-xs text-amber-900">Unable to refresh call activity. Retrying automatically…</p>
                    </div>
                @else
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 sm:p-4">
                        <h3 class="text-sm font-semibold text-amber-950">No call logged in last 10 min</h3>
                        <p class="mt-1 text-xs text-amber-900">Call History view permission is required to display this activity.</p>
                    </div>
                @endisset

                <div data-dashboard-stats="{{ $key }}" class="space-y-4">
                    @if ($loading ?? false)
                        <p class="text-sm text-slate-600">Loading dashboard statistics…</p>
                    @else
                        <dl class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                            @foreach ($section['metrics'] as $label => $count)

                            @php
                                $isSaleMetric = in_array($label, [
                                    'Total Marked as Sale',
                                    'Total Marked as Renew',
                                ], true);
                            @endphp

                            <div @class([
                                'rounded-xl border p-3',
                                'border-emerald-300 bg-emerald-50' => $isSaleMetric,
                                'border-slate-200 bg-slate-50' => !$isSaleMetric,
                            ])>

                                <dt @class([
                                    'text-xs font-medium sm:text-sm',
                                    'text-emerald-800' => $isSaleMetric,
                                    'text-slate-600' => !$isSaleMetric,
                                ])>
                                    {{ $label }}
                                </dt>

                                <dd @class([
                                    'mt-1 text-xl font-semibold tabular-nums',
                                    'text-emerald-700' => $isSaleMetric,
                                    'text-slate-900' => !$isSaleMetric,
                                ])>
                                    {{ number_format($count) }}
                                </dd>

                            </div>

                        @endforeach
                        </dl>

                        @if (isset($section['sales_trend']))

                            @include('partials.sales-trend', [
                                'section' => $section,
                                'key' => $key,
                            ])

                        @endif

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
                    @endif
                </div>
            </section>
        @empty
            <p class="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600">
                Lead statistics are unavailable for this workspace.
            </p>
        @endforelse
    </div>
