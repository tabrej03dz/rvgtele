@php

    $trend = $section['sales_trend'];

    $labels = $trend['labels'];
    $values = $trend['values'];

    $maxValue = max(
        4,
        ceil(max($values) / 4) * 4
    );

    $chartWidth = 520;
    $chartHeight = 140;

    $points = [];
    $coordinates = [];

    foreach ($values as $index => $value) {

        $x = 15 + (
            $index / max(1, count($values) - 1)
        ) * $chartWidth;

        $y = 160 - (
            $value / $maxValue
        ) * $chartHeight;

        $points[] = "{$x},{$y}";

        $coordinates[] = [
            'x' => $x,
            'y' => $y,
        ];
    }

    $linePoints = implode(' ', $points);

    $areaPoints = "15,160 {$linePoints} 535,160";

    $gradientId = 'sales-gradient-' . $key;

@endphp

<div class="rounded-xl bg-[#1c2128] p-4 text-white">

    <div class="mb-4 flex items-center justify-between">

        <div>

            <h3 class="text-sm font-semibold text-slate-200">
                {{ $key === 'normal'
                    ? 'Sales Trend'
                    : 'Renewal Sales Trend' }}
            </h3>

            <div class="mt-2 text-3xl font-bold text-emerald-400">
                {{ number_format($trend['total']) }}
            </div>

            <p class="mt-1 text-xs text-slate-400">
                Recorded sales in last 30 days
            </p>

        </div>

        <span class="rounded-lg bg-emerald-500/10
                     px-3 py-1 text-xs text-emerald-400">
            Last 30 Days
        </span>

    </div>

    <svg
        viewBox="0 0 575 195"
        class="w-full"
        role="img"
        aria-label="Daily sales trend"
    >

        <defs>

            <linearGradient
                id="{{ $gradientId }}"
                x1="0%"
                y1="0%"
                x2="0%"
                y2="100%"
            >

                <stop
                    offset="0%"
                    stop-color="#6ee7b7"
                    stop-opacity="0.30"
                />

                <stop
                    offset="100%"
                    stop-color="#6ee7b7"
                    stop-opacity="0.02"
                />

            </linearGradient>

        </defs>

        {{-- Horizontal Grid Lines --}}

        @for ($i = 0; $i <= 4; $i++)

            @php
                $gridY = 160 - ($i * 35);
                $gridValue = ($maxValue / 4) * $i;
            @endphp

            <line
                x1="15"
                y1="{{ $gridY }}"
                x2="535"
                y2="{{ $gridY }}"
                stroke="#363d46"
                stroke-width="1"
            />

            <text
                x="550"
                y="{{ $gridY + 4 }}"
                fill="#94a3b8"
                font-size="10"
            >
                {{ $gridValue }}
            </text>

        @endfor


        {{-- Green Background Gradient --}}

        <polygon
            points="{{ $areaPoints }}"
            fill="url(#{{ $gradientId }})"
        />


        {{-- Main Green Graph Line --}}

        <polyline
            points="{{ $linePoints }}"
            fill="none"
            stroke="#6ee7b7"
            stroke-width="2.5"
            stroke-linejoin="round"
            stroke-linecap="round"
        />


        {{-- Date Labels --}}

        @foreach ([0, 7, 14, 21, 29] as $index)

            <text
                x="{{ $coordinates[$index]['x'] }}"
                y="185"
                fill="#94a3b8"
                font-size="10"
                text-anchor="middle"
            >
                {{ $labels[$index] }}
            </text>

        @endforeach


        {{-- Hover Points --}}

        @foreach ($coordinates as $index => $point)

            <g class="group cursor-crosshair">

                <rect
                    x="{{ $point['x'] - 8 }}"
                    y="15"
                    width="16"
                    height="145"
                    fill="transparent"
                >
                    <title>
                        {{ $labels[$index] }}:
                        {{ $values[$index] }} Sales
                    </title>
                </rect>

                <line
                    x1="{{ $point['x'] }}"
                    y1="15"
                    x2="{{ $point['x'] }}"
                    y2="160"
                    stroke="#94a3b8"
                    stroke-dasharray="4 4"
                    class="pointer-events-none opacity-0
                           group-hover:opacity-100"
                />

                <circle
                    cx="{{ $point['x'] }}"
                    cy="{{ $point['y'] }}"
                    r="5"
                    fill="#6ee7b7"
                    class="pointer-events-none opacity-0
                           group-hover:opacity-100"
                />

            </g>

        @endforeach

    </svg>

</div>