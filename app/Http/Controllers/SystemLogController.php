<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SystemLogController extends Controller
{
    private const MAX_PREVIEW_BYTES = 256 * 1024;

    public function index(Request $request): Response
    {
        $this->ensureDirectLogin($request);

        $files = [];

        foreach (glob(storage_path('logs/*.log')) ?: [] as $path) {
            $name = basename($path);

            if ($this->isLogFile($name)) {
                $files[] = $name;
            }
        }

        sort($files, SORT_NATURAL | SORT_FLAG_CASE);

        $file = $request->query('file', $files[0] ?? null);

        abort_unless(
            $file === null || (is_string($file) && in_array($file, $files, true)),
            404,
        );

        $content = '';
        $limited = false;

        if ($file !== null) {
            $handle = @fopen($this->logPath($file), 'rb');

            abort_if($handle === false, 503, 'Could not read this log file.');

            try {
                $stat = fstat($handle);

                abort_if($stat === false, 503, 'Could not read this log file.');

                $length = min($stat['size'], self::MAX_PREVIEW_BYTES);
                $offset = $stat['size'] - $length;
                $limited = $offset > 0;

                if ($length > 0) {
                    $content = stream_get_contents($handle, $length, $offset);

                    abort_if($content === false, 503, 'Could not read this log file.');
                }
            } finally {
                fclose($handle);
            }
        }

        $lines = [];

        if ($content !== '') {
            if (str_ends_with($content, "\n")) {
                $content = substr($content, 0, -1);
            }

            $lines = array_reverse(explode("\n", $content));
        }

        $perPage = 25;
        $lastPage = max(1, (int) ceil(count($lines) / $perPage));
        $page = min(LengthAwarePaginator::resolveCurrentPage(), $lastPage);

        $entries = new LengthAwarePaginator(
            array_slice($lines, ($page - 1) * $perPage, $perPage),
            count($lines),
            $perPage,
            $page,
            [
                'path' => route('system-logs.index'),
                'query' => $file === null ? [] : ['file' => $file],
            ],
        );

        return response()
            ->view('system-logs.index', compact('files', 'file', 'entries', 'limited'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, string $file): StreamedResponse
    {
        $this->ensureDirectLogin($request);

        $handle = @fopen($this->logPath($file), 'rb');

        abort_if($handle === false, 503, 'Could not read this log file.');

        return response()->streamDownload(function () use ($handle): void {
            try {
                fpassthru($handle);
            } finally {
                fclose($handle);
            }
        }, $file, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function clear(Request $request, string $file): RedirectResponse
    {
        $this->ensureDirectLogin($request);

        $handle = @fopen($this->logPath($file), 'r+b');
        $cleared = false;

        if ($handle !== false) {
            try {
                $cleared = flock($handle, LOCK_EX | LOCK_NB)
                    && @ftruncate($handle, 0);
            } finally {
                fclose($handle);
            }
        }

        return redirect()
            ->route('system-logs.index', ['file' => $file])
            ->with(
                $cleared ? 'log_viewer_status' : 'log_viewer_error',
                $cleared
                    ? 'Log file cleared.'
                    : 'Could not clear this log. Check write access or try again.',
            );
    }

    private function ensureDirectLogin(Request $request): void
    {
        abort_unless(
            $request->user()?->is_active
                && !$request->session()->has('impersonator_id'),
            403,
        );
    }

    private function logPath(string $file): string
    {
        abort_unless($this->isLogFile($file), 404);

        return storage_path('logs/'.$file);
    }

    private function isLogFile(string $file): bool
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*\.log\z/', $file) !== 1) {
            return false;
        }

        $path = storage_path('logs/'.$file);

        return !is_link($path) && is_file($path);
    }
}