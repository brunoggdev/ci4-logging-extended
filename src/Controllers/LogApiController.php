<?php

declare(strict_types=1);

namespace Brunoggdev\LoggingExtended\Controllers;

use Brunoggdev\LoggingExtended\Config\LoggingExtended;
use Brunoggdev\LoggingExtended\Services\LogViewerService;
use CodeIgniter\Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Read-only JSON API for the Log Viewer. Authentication is handled by the
 * LogApiAuth filter on the route group, not here (unlike LogViewerController,
 * which runs the UI gate in its constructor).
 *
 * All responses are JSON: `{data, meta}` on success, `{error: {code, message}}` on failure.
 */
class LogApiController extends Controller
{
    private LoggingExtended $config;
    private LogViewerService $service;

    public function __construct()
    {
        $this->config  = config('LoggingExtended');
        $this->service = new LogViewerService();
    }

    /**
     * GET api/files — log files, newest first.
     */
    public function files(): ResponseInterface
    {
        $files = $this->service->listFiles();

        return $this->response->setJSON([
            'data' => $files,
            'meta' => ['total' => count($files)],
        ]);
    }

    /**
     * GET api/files/{file} — entries newest first, filtered and paginated.
     *
     * Query params: levels (comma-separated), q, from, to (HH:MM), page, perPage.
     */
    public function entries(string $file): ResponseInterface
    {
        try {
            $filename = $this->service->sanitizeFilename($file);
            $path     = $this->service->resolveExistingPath($filename);
        } catch (PageNotFoundException) {
            return $this->error(404, 'not_found', 'Log file not found.');
        }

        $api = $this->config->apiConfig();

        $params = $this->validateParams([
            'levels'  => $this->request->getGet('levels'),
            'q'       => $this->request->getGet('q'),
            'from'    => $this->request->getGet('from'),
            'to'      => $this->request->getGet('to'),
            'page'    => $this->request->getGet('page'),
            'perPage' => $this->request->getGet('perPage'),
        ], (int) $api['perPage'], (int) $api['maxPerPage']);

        if (is_string($params)) {
            return $this->error(422, 'invalid_parameter', $params);
        }

        $result = $this->service->query(
            $path,
            $params['levels'],
            $params['q'],
            $params['from'],
            $params['to'],
            $params['page'],
            $params['perPage'],
            clampPage: false,
        );

        return $this->response->setJSON([
            'data' => array_map(
                static fn (array $e) => LogViewerService::entryPayload($e, $filename),
                $result['entries'],
            ),
            'meta' => [
                'file'        => $filename,
                'page'        => $result['page'],
                'perPage'     => $params['perPage'],
                'total'       => $result['total'],
                'totalPages'  => $result['totalPages'],
                'levelCounts' => (object) $result['levelCounts'],
            ],
        ]);
    }

    /**
     * Validates raw query params. Returns the normalized values, or an error
     * message string describing the first invalid parameter.
     *
     * @param array<string, mixed> $raw
     *
     * @return array{levels: list<string>, q: string, from: string, to: string, page: int, perPage: int}|string
     */
    public function validateParams(array $raw, int $defaultPerPage, int $maxPerPage): array|string
    {
        foreach ($raw as $name => $value) {
            if ($value !== null && ! is_string($value)) {
                return sprintf('Parameter "%s" must be a single value.', $name);
            }
        }

        $levels = array_values(array_filter(
            array_map('trim', explode(',', strtolower($raw['levels'] ?? ''))),
            static fn (string $l) => $l !== '',
        ));
        $unknown = array_diff($levels, LogViewerService::LEVELS);

        if ($unknown !== []) {
            return sprintf(
                'Unknown level(s): %s. Valid levels: %s.',
                implode(', ', $unknown),
                implode(', ', LogViewerService::LEVELS),
            );
        }

        $times = [];

        foreach (['from', 'to'] as $name) {
            $value = trim($raw[$name] ?? '');

            if ($value !== '' && $this->service->normalizeTime($value) === null) {
                return sprintf('Parameter "%s" must be a time in HH:MM format.', $name);
            }

            $times[$name] = $value;
        }

        $page = $this->positiveInt($raw['page'] ?? null, 1);

        if ($page === null) {
            return 'Parameter "page" must be an integer >= 1.';
        }

        $perPage = $this->positiveInt($raw['perPage'] ?? null, $defaultPerPage);

        if ($perPage === null || $perPage > $maxPerPage) {
            return sprintf('Parameter "perPage" must be an integer between 1 and %d.', $maxPerPage);
        }

        return [
            'levels'  => $levels,
            'q'       => trim($raw['q'] ?? ''),
            'from'    => $times['from'],
            'to'      => $times['to'],
            'page'    => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Returns $default for a missing/empty value, the int for a positive
     * integer string, or null when invalid.
     */
    private function positiveInt(?string $value, int $default): ?int
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (! ctype_digit($value) || (int) $value < 1) {
            return null;
        }

        return (int) $value;
    }

    private function error(int $status, string $code, string $message): ResponseInterface
    {
        return $this->response
            ->setStatusCode($status)
            ->setJSON(['error' => ['code' => $code, 'message' => $message]]);
    }
}
