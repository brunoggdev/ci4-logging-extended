<?php

declare(strict_types=1);

namespace Brunoggdev\LoggingExtended\Tests;

use Brunoggdev\LoggingExtended\Auth\ApiTokens;
use Brunoggdev\LoggingExtended\Config\LoggingExtended;
use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\Router\RouteCollection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use ReflectionProperty;
use RuntimeException;

/**
 * Feature tests for the JSON API: routes (src/Config/Routes.php), the
 * LogApiAuth filter and LogApiController, run through the CI4 request cycle.
 *
 * @internal
 */
final class LogApiTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const TOKEN = 'test-token-value';
    private const FILE  = 'log-2000-01-02.log';

    private string $logPath;
    private string $todayLog;
    private bool $todayLogExisted;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logPath = rtrim(WRITEPATH, '/') . '/logs/' . self::FILE;

        if (! is_dir(dirname($this->logPath))) {
            mkdir(dirname($this->logPath), 0755, true);
        }

        // The audit line is written to today's log; remove it afterwards unless
        // it existed before, so other tests reading that file aren't affected.
        $this->todayLog        = dirname($this->logPath) . '/log-' . date('Y-m-d') . '.log';
        $this->todayLogExisted = is_file($this->todayLog);

        file_put_contents($this->logPath, implode("\n", [
            'INFO - 2000-01-02 08:00:00 --> Morning info',
            'ERROR - 2000-01-02 09:00:00 --> Something failed | user={"id":7}',
            '#0 /app/Foo.php(12): bar()',
            'WARNING - 2000-01-02 10:00:00 --> Careful',
            'ERROR - 2000-01-02 11:00:00 --> Another failure',
        ]) . "\n");

        $this->setTokens('alice:' . ApiTokens::hash(self::TOKEN));
        $this->configure(['enabled' => true]);
    }

    protected function tearDown(): void
    {
        if (is_file($this->logPath)) {
            unlink($this->logPath);
        }

        if (! $this->todayLogExisted && is_file($this->todayLog)) {
            unlink($this->todayLog);
        }

        $this->setTokens(null);
        Factories::reset('config');

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Auth
    // -------------------------------------------------------------------------

    public function testNoTokenReturns401(): void
    {
        $result = $this->get('logs/api/files');

        $result->assertStatus(401);
        $result->assertHeader('WWW-Authenticate', 'Bearer');
        $this->assertSame('unauthorized', $this->json($result)['error']['code']);
    }

    public function testBadTokenReturns401(): void
    {
        $result = $this->withHeaders(['Authorization' => 'Bearer nope'])->get('logs/api/files');

        $result->assertStatus(401);
    }

    public function testEnabledWithoutTokensEnvReturns401(): void
    {
        $this->setTokens(null);

        $result = $this->authed()->get('logs/api/files');

        $result->assertStatus(401);
    }

    public function testValidTokenListsFilesAndWritesAuditLine(): void
    {
        $result = $this->authed()->get('logs/api/files');

        $result->assertStatus(200);
        $body  = $this->json($result);
        $names = array_column($body['data'], 'name');

        $this->assertContains(self::FILE, $names);
        $file = $body['data'][array_search(self::FILE, $names, true)];
        $this->assertSame(['name', 'size', 'bytes', 'modified', 'isToday'], array_keys($file));
        $this->assertSame(count($body['data']), $body['meta']['total']);

        $this->assertLogContains('info', 'Log viewer API request: token=alice path=/logs/api/files');
        $this->assertLogContains('info', 'query={}');
    }

    public function testCallableGateIsAccepted(): void
    {
        $this->configure(['enabled' => true, 'gate' => static fn () => true]);

        $this->get('logs/api/files')->assertStatus(200);

        $this->configure(['enabled' => true, 'gate' => static fn () => false]);

        $this->get('logs/api/files')->assertStatus(401);
    }

    public function testCallableGateExceptionPropagates(): void
    {
        $this->configure(['enabled' => true, 'gate' => static function (): bool {
            throw new RuntimeException('gate exploded');
        }]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('gate exploded');

        $this->get('logs/api/files');
    }

    // -------------------------------------------------------------------------
    // Entries
    // -------------------------------------------------------------------------

    public function testEntriesNewestFirstWithMeta(): void
    {
        $body = $this->json($this->authed()->get('logs/api/files/' . self::FILE));

        $this->assertSame(['Another failure', 'Careful', 'Something failed', 'Morning info'], array_column($body['data'], 'message'));
        $this->assertSame(['#0 /app/Foo.php(12): bar()'], $body['data'][2]['stacktrace']);
        $this->assertSame(['id' => 7], $body['data'][2]['context']['user']);
        $this->assertSame(self::FILE, $body['meta']['file']);
        $this->assertSame(4, $body['meta']['total']);
        $this->assertSame(1, $body['meta']['totalPages']);
        $this->assertSame(['error' => 2, 'warning' => 1, 'info' => 1], $body['meta']['levelCounts']);
    }

    public function testFiltersAndPagination(): void
    {
        $result = $this->authed()->get('logs/api/files/' . self::FILE . '?levels=error,warning&from=09:30&perPage=1&page=2');

        $result->assertStatus(200);
        $body = $this->json($result);

        $this->assertSame(['Careful'], array_column($body['data'], 'message'));
        $this->assertSame(2, $body['meta']['total']);
        $this->assertSame(2, $body['meta']['totalPages']);
        $this->assertSame(1, $body['meta']['perPage']);
        // levelCounts are over the unfiltered file
        $this->assertSame(2, $body['meta']['levelCounts']['error']);
    }

    public function testSearchQuery(): void
    {
        $body = $this->json($this->authed()->get('logs/api/files/' . self::FILE . '?q=user.id=7'));

        $this->assertSame(['Something failed'], array_column($body['data'], 'message'));
    }

    public function testPageBeyondTotalReturnsEmptyData(): void
    {
        $result = $this->authed()->get('logs/api/files/' . self::FILE . '?page=99');

        $result->assertStatus(200);
        $body = $this->json($result);
        $this->assertSame([], $body['data']);
        $this->assertSame(99, $body['meta']['page']);
    }

    public function testUnknownLevelReturns422(): void
    {
        $result = $this->authed()->get('logs/api/files/' . self::FILE . '?levels=error,fatal');

        $result->assertStatus(422);
        $this->assertSame('invalid_parameter', $this->json($result)['error']['code']);
    }

    public function testPerPageAboveMaxReturns422(): void
    {
        $this->authed()->get('logs/api/files/' . self::FILE . '?perPage=500')->assertStatus(422);
    }

    public function testInvalidPageAndTimeReturn422(): void
    {
        $this->authed()->get('logs/api/files/' . self::FILE . '?page=0')->assertStatus(422);
        $this->authed()->get('logs/api/files/' . self::FILE . '?page=abc')->assertStatus(422);
        $this->authed()->get('logs/api/files/' . self::FILE . '?from=25:00')->assertStatus(422);
    }

    public function testMissingFileReturns404Json(): void
    {
        $result = $this->authed()->get('logs/api/files/log-1999-01-01.log');

        $result->assertStatus(404);
        $this->assertSame('not_found', $this->json($result)['error']['code']);

        $this->authed()->get('logs/api/files/not-a-log.txt')->assertStatus(404);
    }

    // -------------------------------------------------------------------------
    // Routes
    // -------------------------------------------------------------------------

    public function testApiRouteIsNotCapturedByUiSegmentRoute(): void
    {
        $routes = $this->loadPackageRoutes();

        // Registration order: API routes come before the UI (:segment) catch-all.
        $keys = array_keys($routes->getRoutes('GET'));
        $this->assertLessThan(
            array_search('logs/([^/]+)', $keys, true),
            array_search('logs/api/files', $keys, true),
        );

        // Unauthenticated: the API filter answers (401 JSON), not the UI gate (404 HTML).
        $this->get('logs/api/files')->assertStatus(401);
    }

    public function testUiFiltersAreNotAppliedToApi(): void
    {
        $this->configure(['enabled' => true], ['routes' => ['path' => 'logs', 'filters' => ['csrf']]]);

        $routes = $this->loadPackageRoutes();

        $this->assertSame(['Brunoggdev\LoggingExtended\Filters\LogApiAuth'], $routes->getFiltersForRoute('logs/api/files', 'GET'));
        $this->assertSame(['csrf'], $routes->getFiltersForRoute('logs/([^/]+)', 'GET'));
    }

    public function testRouteFilterOptionShape(): void
    {
        // One filter is passed as a string (works on CI4 < 4.5 without multipleFilters)
        $this->configure(['enabled' => true], ['routes' => ['path' => 'logs', 'filters' => ['csrf']]]);
        $groups = $this->captureGroupOptions();

        $this->assertSame('csrf', $groups['logs']['filter']);
        $this->assertSame('Brunoggdev\LoggingExtended\Filters\LogApiAuth', $groups['logs/api']['filter']);

        // Several filters are passed as an array
        $this->configure(['enabled' => true, 'filters' => ['throttle']], ['routes' => ['path' => 'logs', 'filters' => ['csrf', 'auth']]]);
        $groups = $this->captureGroupOptions();

        $this->assertSame(['csrf', 'auth'], $groups['logs']['filter']);
        $this->assertSame(['Brunoggdev\LoggingExtended\Filters\LogApiAuth', 'throttle'], $groups['logs/api']['filter']);

        // No filters: no filter option
        $this->configure(['enabled' => true]);
        $this->assertArrayNotHasKey('filter', $this->captureGroupOptions()['logs']);
    }

    public function testApiFiltersAreAppended(): void
    {
        $this->configure(['enabled' => true, 'filters' => ['throttle']]);

        $filters = $this->loadPackageRoutes()->getFiltersForRoute('logs/api/files', 'GET');

        $this->assertSame(['Brunoggdev\LoggingExtended\Filters\LogApiAuth', 'throttle'], $filters);
    }

    public function testApiRoutesAbsentWhenDisabledOrKeyMissing(): void
    {
        $this->configure(['enabled' => false]);
        $this->assertArrayNotHasKey('logs/api/files', $this->loadPackageRoutes()->getRoutes('GET'));

        $this->configure(null);
        $this->assertArrayNotHasKey('logs/api/files', $this->loadPackageRoutes()->getRoutes('GET'));
    }

    public function testApiRoutesRegisteredEvenWhenViewerDisabled(): void
    {
        $this->configure(['enabled' => true], ['enabled' => false]);

        $routes = $this->loadPackageRoutes()->getRoutes('GET');

        $this->assertArrayHasKey('logs/api/files', $routes);
        $this->assertArrayNotHasKey('logs/([^/]+)', $routes);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Injects a LoggingExtended config. $api = null removes the `api` key
     * (simulates a config published before 1.6).
     *
     * @param array<string, mixed>|null $api
     * @param array<string, mixed>      $viewer Overrides for other viewer keys
     */
    private function configure(?array $api, array $viewer = []): void
    {
        $config         = new LoggingExtended();
        $config->viewer = array_replace($config->viewer, $viewer);

        if ($api === null) {
            unset($config->viewer['api']);
        } else {
            $config->viewer['api'] = array_replace(LoggingExtended::API_DEFAULTS, $api);
        }

        Factories::injectMock('config', 'LoggingExtended', $config);
        $this->loadPackageRoutes();
    }

    /**
     * Builds a fresh RouteCollection from this package's Routes.php only, and
     * makes it the one the feature test request uses.
     */
    private function loadPackageRoutes(): RouteCollection
    {
        $routes = Services::routes(false);

        (static function (RouteCollection $routes): void {
            require __DIR__ . '/../src/Config/Routes.php';
        })($routes);

        // Prevent loadRoutes() from pulling in app/discovered route files.
        (new ReflectionProperty(RouteCollection::class, 'didDiscover'))->setValue($routes, true);

        Services::injectMock('routes', $routes);
        $this->routes = $routes;

        return $routes;
    }

    /**
     * Runs Routes.php against a RouteCollection that records the options
     * passed to each group() call, keyed by group name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function captureGroupOptions(): array
    {
        $routes = new class (service('locator'), config('Modules'), config('Routing')) extends RouteCollection {
            /**
             * @var array<string, array<string, mixed>>
             */
            public array $groupOptions = [];

            public function group(string $name, ...$params)
            {
                $this->groupOptions[$name] = is_array($params[0] ?? null) ? $params[0] : [];

                return parent::group($name, ...$params);
            }
        };

        (static function (RouteCollection $routes): void {
            require __DIR__ . '/../src/Config/Routes.php';
        })($routes);

        return $routes->groupOptions;
    }

    private function authed(): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . self::TOKEN]);
    }

    private function setTokens(?string $value): void
    {
        if ($value === null) {
            putenv('LOG_VIEWER_API_TOKENS');
            unset($_ENV['LOG_VIEWER_API_TOKENS'], $_SERVER['LOG_VIEWER_API_TOKENS']);

            return;
        }

        putenv('LOG_VIEWER_API_TOKENS=' . $value);
        $_ENV['LOG_VIEWER_API_TOKENS']    = $value;
        $_SERVER['LOG_VIEWER_API_TOKENS'] = $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(TestResponse $result): array
    {
        return json_decode((string) $result->getJSON(), true, 512, JSON_THROW_ON_ERROR);
    }
}
