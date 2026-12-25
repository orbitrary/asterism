<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Assistant\Assistant;
use App\Assistant\ModelClient;
use App\Catalog\Catalog;
use App\Catalog\Connection;
use App\Catalog\DiscoveryOptions;
use App\Catalog\OpenApiSource;
use App\Configuration\GatewayConfig;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Gateway\Activity;
use App\Gateway\Gateway;
use App\Gateway\HttpExecutor;
use App\Gateway\ToolFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Exercise remote OpenAPI failures through Symfony's HTTP streaming contract. */
final class OpenApiUpstreamTest extends TestCase
{
    private const SPEC = <<<'YAML'
        openapi: 3.0.3
        info: {title: Weather, version: '1'}
        paths:
          /forecast:
            get:
              operationId: forecast
              responses: {'200': {description: OK}}
        YAML;

    /** A valid document at the exact byte limit remains usable. */
    public function testStreamAtLimit(): void
    {
        $response = new MockResponse([self::SPEC, str_repeat(' ', OpenApiSource::MAX_BYTES - strlen(self::SPEC))]);
        $tools = (new OpenApiUpstream(new MockHttpClient($response)))->discover($this->service('good'));

        self::assertSame(['forecast'], array_keys($tools));
        self::assertFalse($response->getRequestOptions()['buffer']);
    }

    /** The transfer must stop on the first excess byte, before reading another chunk. */
    public function testOversizedStream(): void
    {
        $response = new MockResponse([
            str_repeat(' ', OpenApiSource::MAX_BYTES),
            'x',
            new TransportException('Unexpected read past size limit.'),
        ]);

        $this->assertFailure($response, 'specification_too_large');
    }

    /** A partial transfer cannot publish even an apparently complete document. */
    public function testInterruptedStream(): void
    {
        $this->assertFailure(new MockResponse([self::SPEC, new TransportException('Private diagnostic')]));
    }

    /** No second request can carry service credentials to the redirect destination. */
    public function testRedirect(): void
    {
        $response = new MockResponse(self::SPEC, [
            'http_code' => 307,
            'response_headers' => ['Location: https://other.example.org/openapi.yaml'],
        ]);
        $this->assertFailure($response);

        self::assertSame('https://bad.example.org/v1/openapi.yaml', $response->getRequestUrl());
        self::assertContains('Authorization: Bearer synthetic-token', $response->getRequestOptions()['headers']);
        self::assertSame(0, $response->getRequestOptions()['max_redirects']);
    }

    /** Only HTTP 200 is a complete listing, even when the response contains valid YAML. */
    #[DataProvider('failedStatuses')]
    public function testStatus(int $status): void
    {
        $this->assertFailure(new MockResponse(self::SPEC, ['http_code' => $status]));
    }

    /** @return iterable<array{int}> */
    public static function failedStatuses(): iterable
    {
        foreach ([201, 206, 401, 403, 429, 500] as $status) {
            yield [$status];
        }
    }

    /** A revoked token must invalidate its cached catalog without repeating the request. */
    public function testRefusedRefresh(): void
    {
        $http = new MockHttpClient([
            new MockResponse(self::SPEC),
            new MockResponse('Private diagnostic', ['http_code' => 401]),
        ]);
        $clock = new MockClock();
        $discovery = new Discovery(
            new McpUpstream($http),
            new OpenApiUpstream($http),
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            $clock
        );
        $caller = new Principal('alex', 'alex', []);
        $service = $this->service('good');
        self::assertCount(1, $discovery->operations($service, $caller, refresh: true));
        $clock->sleep(3601);
        try {
            $discovery->operations($service, $caller, refresh: true);
            self::fail('OpenAPI used a stale catalog after a refusal.');
        } catch (ToolFailure) {
            self::assertSame([], $discovery->previous($service, $caller));
        }
        self::assertSame(2, $http->getRequestsCount());
    }

    /** A broken first service must not prevent discovery or execution of a healthy second one. */
    public function testServiceIsolation(): void
    {
        $http = new MockHttpClient(static fn (string $method, string $url) => match ($method . ' ' . $url) {
            'GET https://bad.example.org/v1/openapi.yaml' => new MockResponse(
                'Private diagnostic',
                ['http_code' => 500],
            ),
            'GET https://good.example.org/v1/openapi.yaml' => new MockResponse(self::SPEC),
            'GET https://good.example.org/v1/forecast' => new JsonMockResponse(['temperature' => 12]),
            default => self::fail('Unexpected upstream request.'),
        });
        $cache = new ArrayAdapter();
        $clock = new MockClock();
        $locks = new LockFactory(new InMemoryStore());
        $mcp = new McpUpstream($http);
        $discovery = new Discovery($mcp, new OpenApiUpstream($http), $cache, $locks, $clock);
        $gateway = new Gateway(
            new HttpExecutor($http),
            new Activity($cache, $clock, $locks, new NullLogger()),
            $mcp,
            new Assistant(new ModelClient($http))
        );
        $connections = ['bad' => $this->service('bad'), 'good' => $this->service('good')];
        $config = new GatewayConfig([], $connections, Decision::Permit, []);
        $caller = new Principal('alex', 'alex', []);
        try {
            $discovery->operations($connections['bad'], $caller, refresh: true);
            self::fail('The unavailable specification was published.');
        } catch (ToolFailure $error) {
            self::assertSame('specification_unavailable', $error->getMessage());
        }
        $discovery->operations($connections['good'], $caller, refresh: true);
        $search = $gateway->run(new Catalog($caller, $config, $discovery), 'list', ['search' => 'forecast']);

        self::assertSame(['good_forecast'], array_column($search['items'], 'name'));
        self::assertSame(['bad' => 'discovery_required'], (array) $search['unavailable']);
        self::assertSame([], $discovery->previous($connections['bad'], $caller));
        $result = $gateway->run(new Catalog($caller, $config, $discovery), 'call', [
            'tool' => 'good_forecast', 'arguments' => new \stdClass(),
        ]);
        self::assertSame(12, $result['result']->temperature);
        self::assertSame(3, $http->getRequestsCount());
    }

    /** Check the public error and request count without returning any transport detail. */
    private function assertFailure(MockResponse $response, string $reason = 'specification_unavailable'): void
    {
        $http = new MockHttpClient($response);
        try {
            (new OpenApiUpstream($http))->discover($this->service('bad'));
            self::fail('Discovery accepted a failed transfer.');
        } catch (ToolFailure $error) {
            self::assertSame(503, $error->status);
            self::assertSame($reason, $error->getMessage());
        }
        self::assertSame(1, $http->getRequestsCount());
    }

    /** Supply a remote path relative to the configured API base. */
    private function service(string $id): Connection
    {
        return new Connection(
            $id,
            $id,
            $id,
            "https://$id.example.org/v1/",
            new Policy(),
            [],
            'synthetic-token',
            new DiscoveryOptions(60, false, []),
            new OpenApiSource('/openapi.yaml'),
        );
    }
}
