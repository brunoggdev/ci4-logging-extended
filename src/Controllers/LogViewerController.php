<?php

declare(strict_types=1);

namespace Brunoggdev\LoggingExtended\Controllers;

use Brunoggdev\LoggingExtended\Config\LoggingExtended;
use Brunoggdev\LoggingExtended\Services\LogViewerService;
use CodeIgniter\Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use Throwable;

class LogViewerController extends Controller
{
    private LoggingExtended $config;
    private LogViewerService $service;

    public function __construct()
    {
        $this->config  = config('LoggingExtended');
        $this->service = new LogViewerService();

        $gate        = $this->config->viewer['gate'];
        $isLoginPage = service('router')->methodName() === 'login';

        if ($gate === null) {
            throw new PageNotFoundException();
        }

        if ($gate === LoggingExtended::GATE_LOGIN && ! $isLoginPage) {
            $this->enforceLoginCookie();
        } elseif ($gate !== LoggingExtended::GATE_LOGIN && ! $gate()) {
            throw new PageNotFoundException();
        }
    }

    public function index()
    {
        return view('\Brunoggdev\LoggingExtended\Views\log_viewer', [
            'logFiles'     => $this->service->listFiles(),
            'viewerConfig' => $this->config,
            'filename'     => null,
            'entries'      => null,
            'levelCounts'  => [],
            'activeLevels' => [],
            'searchQuery'  => '',
            'timeFrom'     => '',
            'timeTo'       => '',
            'page'         => 1,
            'totalPages'   => 1,
            'total'        => 0,
            'isToday'      => false,
        ]);
    }

    public function show(string $filename)
    {
        $filename = $this->service->sanitizeFilename($filename);
        $path     = $this->service->resolveExistingPath($filename);

        $activeLevels = array_values(array_filter(
            explode(',', $this->request->getGet('levels') ?? ''),
            static fn ($l) => $l !== '',
        ));
        $query   = trim($this->request->getGet('q') ?? '');
        $from    = $this->service->normalizeTime($this->request->getGet('from') ?? '') ?? '';
        $to      = $this->service->normalizeTime($this->request->getGet('to') ?? '') ?? '';
        $perPage = $this->config->viewer['perPage'];

        $page   = (int) ($this->request->getGet('page') ?? 1);
        $result = $this->service->query($path, $activeLevels, $query, $from, $to, $page, $perPage);

        return view('\Brunoggdev\LoggingExtended\Views\log_viewer', [
            'logFiles'     => $this->service->listFiles(),
            'viewerConfig' => $this->config,
            'filename'     => $filename,
            'entries'      => $result['entries'],
            'levelCounts'  => $result['levelCounts'],
            'activeLevels' => $activeLevels,
            'searchQuery'  => $query,
            'timeFrom'     => $from,
            'timeTo'       => $to,
            'page'         => $result['page'],
            'totalPages'   => $result['totalPages'],
            'total'        => $result['total'],
            'perPage'      => $perPage,
            'isToday'      => $filename === 'log-' . date('Y-m-d') . '.log',
        ]);
    }

    public function download(string $filename)
    {
        return $this->response->download($this->service->resolveExistingPath($filename), null);
    }

    public function login()
    {
        $basePath = $this->basePath();

        if ($this->request->is('post')) {
            $password = $this->request->getPost('password') ?? '';
            $hash     = env('LOG_VIEWER_PASSWORD_HASH', '');

            if ($hash !== '' && password_verify($password, $hash)) {
                $this->setLoginCookie();

                return redirect()->to($this->safeRedirect($this->request->getPost('redirect') ?? '', $basePath))->withCookies();
            }

            return view('\Brunoggdev\LoggingExtended\Views\log_viewer_login', [
                'basePath' => $basePath,
                'redirect' => $this->request->getPost('redirect') ?? '',
                'error'    => true,
            ]);
        }

        return view('\Brunoggdev\LoggingExtended\Views\log_viewer_login', [
            'basePath' => $basePath,
            'redirect' => $this->request->getGet('redirect') ?? '',
            'error'    => false,
        ]);
    }

    /**
     * Validates the HMAC login cookie. Redirects to the login page if missing or invalid.
     */
    private function enforceLoginCookie(): void
    {
        $cookie = $_COOKIE['lv_auth'] ?? '';

        if (! $this->isValidLoginCookie($cookie)) {
            $redirect = urlencode(current_url());
            header('Location: ' . site_url($this->basePath() . '/login') . '?redirect=' . $redirect);

            exit;
        }
    }

    private function isValidLoginCookie(string $cookie): bool
    {
        if ($cookie === '') {
            return false;
        }

        $parts = explode('|', $cookie, 2);

        if (count($parts) !== 2) {
            return false;
        }

        [$expiry, $token] = $parts;

        if ((int) $expiry < time()) {
            return false;
        }

        $hash     = env('LOG_VIEWER_PASSWORD_HASH', '');
        $expected = hash_hmac('sha256', 'lv_authed|' . $expiry, $hash);

        return hash_equals($expected, $token);
    }

    private function setLoginCookie(): void
    {
        $expiry = time() + (4 * HOUR);
        $hash   = env('LOG_VIEWER_PASSWORD_HASH', '');
        $token  = hash_hmac('sha256', 'lv_authed|' . $expiry, $hash);

        service('response')->setCookie([
            'name'     => 'lv_auth',
            'value'    => $expiry . '|' . $token,
            'expire'   => 4 * HOUR,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => service('request')->isSecure(),
        ]);
    }

    public function delete(string $filename)
    {
        $this->deleteFile($filename);

        return redirect()->to(site_url($this->basePath()));
    }

    public function deleteMultiple()
    {
        foreach ((array) ($this->request->getPost('filenames') ?? []) as $filename) {
            try {
                $this->deleteFile((string) $filename);
            } catch (Throwable) {
                // Skip invalid or non-existent filenames silently
            }
        }

        return redirect()->to(site_url($this->basePath()));
    }

    private function basePath(): string
    {
        return trim($this->config->viewer['routes']['path'], '/');
    }

    private function deleteFile(string $filename): void
    {
        $path = $this->service->logDir() . $this->service->sanitizeFilename($filename);

        if (file_exists($path)) {
            unlink($path);
            $this->service->clearCache($path);
        }
    }

    /**
     * Only allows post-login redirects back into the viewer, preventing an
     * open redirect via a crafted ?redirect= link.
     */
    private function safeRedirect(string $redirect, string $basePath): string
    {
        $fallback = site_url($basePath);

        return $redirect !== '' && str_starts_with($redirect, $fallback) ? $redirect : $fallback;
    }

    public function stream(): void
    {
        // Release the session lock so other requests aren't blocked while we stream.
        // Note: PHP's built-in single-threaded server will still block; use a proper
        // web server (Apache, Nginx, FrankenPHP) for concurrent SSE + normal requests.
        session_write_close();

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');

        set_time_limit(0);
        ignore_user_abort(true);

        $logFile = $this->service->logDir() . 'log-' . date('Y-m-d') . '.log';
        $pos     = file_exists($logFile) ? (int) filesize($logFile) : 0;

        while (true) {
            if (connection_aborted()) {
                break;
            }

            if (file_exists($logFile)) {
                clearstatcache(true, $logFile);
                $newSize = (int) filesize($logFile);

                if ($newSize > $pos) {
                    $handle = fopen($logFile, 'rb');
                    fseek($handle, $pos);
                    $chunk = fread($handle, $newSize - $pos);
                    fclose($handle);
                    $pos = $newSize;

                    // Group the chunk's raw lines into complete entries so that
                    // stacktrace continuations are merged and sent as one SSE event.
                    $entries = $this->service->groupLines(explode("\n", trim((string) $chunk)));

                    foreach ($entries as $entry) {
                        echo 'data: ' . json_encode($entry) . "\n\n";
                        flush();
                    }
                }
            }

            usleep(500_000);
        }

        exit;
    }
}
