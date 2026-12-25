<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\Catalog;
use App\Catalog\Connection;
use App\Catalog\DiscoveryOptions;
use App\Catalog\OpenApiSource;
use App\Configuration\GatewayConfig;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Gateway\Deadline;
use App\Gateway\OpenApi;
use App\Gateway\ToolFailure;
use App\Tests\Fixtures\Upstreams;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Simulate slow services on one clock, with no network or wall-clock sleeps. */
final class DiscoveryBudgetTest extends TestCase
{
    private const SPEC = <<<'YAML'
        openapi: 3.0.3
        info: {title: Test, version: '1'}
        paths:
          /list:
            get:
              operationId: list
              responses: {'200': {description: OK}}
        YAML;

    /** Search reads only published listings, without consuming the caller’s network budget. */
    public function testColdSearch(): void
    {
        $clock = new MockClock();
        $caller = new Principal('alex', 'alex', []);
        $limits = [];
        $http = new MockHttpClient(static function ($method, $url, $options) use (&$limits, $clock) {
            $limits[] = $options['max_duration'];
            $clock->sleep(min(0.75, $options['max_duration']));

            return new MockResponse(self::SPEC);
        });
        $discovery = $this->discovery($http, $clock);
        $config = $this->config('one', 'two', 'next', 'warm', 'file');
        $discovery->operations($config->connections['warm'], $caller, refresh: true);
        $discovery->operations($config->connections['file'], $caller, refresh: true);
        $limits = [];
        $outer = new Deadline($clock, 'assistant_timeout');
        $catalog = new Catalog($caller, $config, $discovery);
        $entries = iterator_to_array($catalog->entries(deadline: $outer));
        self::assertSame([], $limits);
        self::assertSame(['warm_list', 'file_list'], array_keys($entries));
        self::assertSame(
            array_fill_keys(['one', 'two', 'next'], 'discovery_required'),
            $catalog->failures()
        );
        self::assertSame([], $discovery->previous($config->connections['two'], $caller));
        $clock->sleep(29);
        self::assertSame(1.0, $outer->remaining());
    }

    /** The shared limit cannot extend an existing limit from the model request. */
    public function testParentBudget(): void
    {
        $clock = new MockClock();
        $outer = new Deadline($clock, 'assistant_timeout');
        $clock->sleep(29.75);
        $response = new MockResponse(self::SPEC);
        $discovery = $this->discovery(new MockHttpClient($response), $clock);
        $tools = $discovery->operations(
            $this->config('one')->connections['one'],
            new Principal('alex', 'alex', []),
            refresh: true,
            deadline: $outer,
        );
        self::assertCount(1, $tools);
        self::assertSame(0.25, $response->getRequestOptions()['max_duration']);
    }

    /** A fraction of a millisecond cannot be passed to transports using integer milliseconds. */
    public function testSubMillisecondRemainder(): void
    {
        $clock = new MockClock();
        $outer = new Deadline($clock);
        $clock->sleep(29.9995);
        $http = new MockHttpClient(new MockResponse(self::SPEC));
        try {
            $this->discovery($http, $clock)->operations(
                $this->config('one')->connections['one'],
                new Principal('alex', 'alex', []),
                refresh: true,
                deadline: new Deadline(error: 'discovery_timeout', parent: $outer),
            );
            self::fail('Discovery exceeded the parent deadline.');
        } catch (ToolFailure $error) {
            self::assertSame('discovery_timeout', $error->getMessage());
        }
        self::assertSame(0, $http->getRequestsCount());
    }

    /** Both public catalog projections stay offline for unpublished services. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testBothProjections(bool $spec): void
    {
        $response = new MockResponse(self::SPEC);
        $http = new MockHttpClient($response);
        $discovery = $this->discovery($http, new MockClock());
        $catalog = new Catalog(new Principal('alex', 'alex', []), $this->config('one'), $discovery);
        if ($spec) {
            self::assertObjectNotHasProperty('/api/tools/one_list', OpenApi::document($catalog)['paths']);
        } else {
            self::assertSame(0, $catalog->page(['search' => 'list'])['total']);
        }
        self::assertSame(0, $http->getRequestsCount());
    }

    /** Initialization and each page must share the same shrinking time limit. */
    public function testMcpProtocolRequests(): void
    {
        $clock = new MockClock();
        $deadline = new Deadline($clock, 'discovery_timeout');
        $clock->sleep(29);
        $upstream = new Upstreams($clock);
        $limits = [];
        $upstream->onRequest = static function (array $options) use (&$limits, $clock): void {
            $limits[] = $options['max_duration'];
            $clock->sleep(0.25);
        };
        $git = new Connection(
            'git',
            'Git',
            'gh',
            'https://git.example.org/mcp',
            new Policy(),
            [],
            null,
            new DiscoveryOptions(1, false, []),
        );
        $remote = new McpUpstream($upstream->client());
        $remote->discover($git, $deadline);
        self::assertSame([1.0, 0.75, 0.5, 0.25], $limits);
        try {
            $remote->discover($git, $deadline);
            self::fail('Discovery continued after the deadline.');
        } catch (ToolFailure $error) {
            self::assertSame('discovery_timeout', $error->getMessage());
            self::assertSame(4, $upstream->requests);
        }
    }

    /** Use a one-second limit and one local specification at the end of the service list. */
    private function config(string ...$ids): GatewayConfig
    {
        $services = [];
        foreach ($ids as $id) {
            $source = 'file' === $id ? new OpenApiSource('test.yaml', self::SPEC) : new OpenApiSource('/spec');
            $services[$id] = new Connection(
                $id,
                $id,
                $id,
                "https://$id.example.org",
                new Policy(),
                [],
                null,
                new DiscoveryOptions(1, false, []),
                $source
            );
        }

        return new GatewayConfig([], $services, Decision::Permit, [], discoveryTimeout: 1);
    }

    /** Each test starts with a cold cache shared across its service requests. */
    private function discovery(MockHttpClient $http, MockClock $clock): Discovery
    {
        return new Discovery(
            new McpUpstream($http),
            new OpenApiUpstream($http),
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            $clock
        );
    }
}
