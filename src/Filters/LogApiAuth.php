<?php

declare(strict_types=1);

namespace Brunoggdev\LoggingExtended\Filters;

use Brunoggdev\LoggingExtended\Auth\ApiTokens;
use Brunoggdev\LoggingExtended\Config\LoggingExtended;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Gate for the Log Viewer JSON API (`{viewer.routes.path}/api/*`).
 *
 * With `api.gate = GATE_TOKEN` it requires `Authorization: Bearer <token>`
 * matching one of the hashes in LOG_VIEWER_API_TOKENS; with a callable gate it
 * calls it. Every authenticated request writes an `info` audit line (token
 * name, path, query params) — never the token itself.
 */
class LogApiAuth implements FilterInterface
{
    /**
     * @param IncomingRequest $request
     * @param mixed|null      $arguments
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        /** @var LoggingExtended $config */
        $config = config('LoggingExtended');
        $client = $this->authenticate($request, $config->apiConfig()['gate']);

        if ($client === null) {
            return service('response')
                ->setStatusCode(401)
                ->setHeader('WWW-Authenticate', 'Bearer')
                ->setJSON(['error' => [
                    'code'    => 'unauthorized',
                    'message' => 'Missing or invalid API token.',
                ]]);
        }

        // Values go in the message itself so the line is complete with any logger
        // (CI4's stock logger drops context keys that aren't placeholders).
        log_message('info', 'Log viewer API request: token={token_name} path={path} query={query}', [
            'token_name' => $client,
            'path'       => '/' . ltrim($request->getPath(), '/'),
            'query'      => json_encode((object) ($request->getGet() ?: []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }

    /**
     * Returns the authenticated client name (token name, or "callable" for a
     * callable gate), or null when the request is not authorized.
     *
     * @param callable|string|null $gate
     */
    public function authenticate(RequestInterface $request, mixed $gate): ?string
    {
        if ($gate === LoggingExtended::GATE_TOKEN) {
            if (! preg_match('/^Bearer\s+(\S+)\s*$/i', $request->getHeaderLine('Authorization'), $m)) {
                return null;
            }

            return ApiTokens::verify($m[1], ApiTokens::parse((string) env('LOG_VIEWER_API_TOKENS', '')));
        }

        if (is_callable($gate)) {
            return (bool) $gate() ? 'callable' : null;
        }

        return null;
    }
}
