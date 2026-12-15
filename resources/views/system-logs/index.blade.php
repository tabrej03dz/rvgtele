@extends('layouts.crm')

@section('title', 'System Logs')

@section('content')
    <div class="mx-auto max-w-7xl space-y-5">
        <h1 class="text-2xl font-bold text-slate-900">System Logs</h1>

        @if (session('log_viewer_status'))
            <p role="status" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">
                {{ session('log_viewer_status') }}
            </p>
        @endif

        @if (session('log_viewer_error'))
            <p role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800">
                {{ session('log_viewer_error') }}
            </p>
        @endif

        <div class="grid gap-4 lg:grid-cols-[15rem_minmax(0,1fr)]">
            <nav
                aria-label="Log files"
                class="max-h-72 space-y-1 overflow-y-auto rounded-xl border border-slate-200 bg-white p-3 lg:max-h-[65vh]"
            >
                @forelse ($files as $name)
                    <a
                        href="{{ route('system-logs.index', ['file' => $name]) }}"
                        @if ($file === $name) aria-current="page" @endif
                        @class([
                            'block break-all rounded-lg px-3 py-2 text-sm',
                            'bg-blue-50 font-semibold text-blue-800' => $file === $name,
                            'text-slate-700 hover:bg-slate-100' => $file !== $name,
                        ])
                    >
                        {{ $name }}
                    </a>
                @empty
                    <p class="px-3 py-2 text-sm text-slate-500">
                        No .log files found in storage/logs.
                    </p>
                @endforelse
            </nav>

            <section class="min-w-0 overflow-hidden rounded-xl border border-slate-200 bg-white">
                @if ($file !== null)
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 p-4">
                        <h2 class="break-all font-semibold text-slate-900">{{ $file }}</h2>

                        <div class="flex flex-wrap items-center gap-2">
                            <a
                                href="{{ route('system-logs.download', ['file' => $file]) }}"
                                class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium"
                            >
                                Download
                            </a>

                            <form
                                method="POST"
                                action="{{ route('system-logs.clear', ['file' => $file]) }}"
                                onsubmit="return window.confirm('Clear all contents of the selected log file?');"
                            >
                                @csrf

                                <button
                                    type="submit"
                                    class="rounded-lg bg-red-700 px-3 py-2 text-sm font-semibold text-white hover:bg-red-800"
                                >
                                    Clear file
                                </button>
                            </form>
                        </div>
                    </div>

                    @if ($limited)
                        <p class="border-b border-slate-200 px-4 py-2 text-xs text-slate-600">
                            Showing the latest 256 KB. The oldest visible line may be partial.
                            Download to see the full file.
                        </p>
                    @endif

                    <div class="max-h-[65vh] overflow-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="border-b border-slate-200 bg-slate-100">
                                <tr>
                                    <th scope="col" class="px-4 py-2">Log content (newest first)</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($entries as $line)
                                    <tr class="border-b border-slate-100 even:bg-slate-50">
                                        <td class="px-4 py-2">
                                            <pre class="min-h-4 whitespace-pre-wrap break-all font-mono text-xs">{{ rtrim($line, "\r") }}</pre>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td class="px-4 py-6 text-slate-500">This log file is empty.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    @if ($entries->hasPages())
                        <div class="p-4">{{ $entries->links() }}</div>
                    @endif
                @else
                    <p class="p-4 text-sm text-slate-500">
                        Logs will appear here when the application writes a log file.
                    </p>
                @endif
            </section>
        </div>
    </div>
@endsection