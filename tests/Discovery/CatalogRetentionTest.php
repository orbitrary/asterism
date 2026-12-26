<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Catalog\DiscoveryOptions;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Gateway\ToolFailure;
use App\Tests\Fixtures\Upstreams;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Rotate catalog contexts without accumulating copies or invalidating unrelated snapshots. */
final class CatalogRetentionTest extends TestCase
{
    private MockClock $clock;
    private Upstreams $fixtures;
    private ArrayAdapter $cache;
    private Discovery $discovery;

    /** Use one cache and lock store across simulated requests. */
    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->fixtures = new Upstreams($this->clock);
        $this->cache = new ArrayAdapter();
        $this->discovery = $this->discovery(false);
    }

    /** Rotating the discovery credential keeps one slot per connection. */
    #[TestWith([0])]
    #[TestWith([1])]
    public function testRotation(int $minutes): void
    {
        $original = $this->service(0, $minutes);
        $second = $this->service(0, $minutes, 'two');
        $this->discovery->operations($second, refresh: true);
        $this->discovery->operations($original, refresh: true);
        for ($version = 1; $version <= 12; ++$version) {
            $new = $this->service($version, $minutes);
            self::assertSame([], $this->discovery->previous($new));
            self::assertCount(2, $this->discovery->operations($new, refresh: true));
        }
        self::assertCount(2, array_filter($this->cache->getValues()));
        self::assertSame([], $this->discovery->previous($original));
        $requests = $this->fixtures->requests;
        $this->discovery->operations($new);
        $this->discovery->operations($second);
        self::assertSame($requests, $this->fixtures->requests);
        self::assertStringNotContainsString('secret-value', serialize($this->cache->getValues()));
    }

    /** A group change re-evaluates permissions on the same listing, even after the legacy interval. */
    public function testGroups(): void
    {
        $service = $this->service(0);
        $rule = new Policy(permit: ['editors']);
        $this->fixtures->largeCatalog = true;
        $this->discovery->operations($service, refresh: true);
        $requests = $this->fixtures->requests;
        $this->clock->sleep(90 * 86400);
        foreach ([[[], Decision::Deny], [['editors'], Decision::Permit], [[], Decision::Deny]] as [$groups, $access]) {
            $tools = $this->discovery->operations($service);
            self::assertCount(1001, $tools);
            $caller = new Principal('alex', 'alex', $groups);
            self::assertSame($access, $rule->decide($caller, Decision::Deny, reset($tools)->policy));
        }
        self::assertSame($requests, $this->fixtures->requests);
        self::assertCount(1, array_filter($this->cache->getValues()));
    }

    /** Neither a preview nor a failed replacement can erase or reuse another context's snapshot. */
    public function testRefusedReplacement(): void
    {
        $this->discovery->operations($this->service(0), refresh: true);
        $original = $this->cache->getValues();
        $this->discovery->candidates($this->service(1));
        self::assertSame($original, $this->cache->getValues());
        try {
            $this->discovery(true)->operations($this->service(1), refresh: true);
            self::fail('The previous identity was used after refusal.');
        } catch (ToolFailure $error) {
            self::assertTrue($error->accessDenied);
            self::assertCount(2, $this->discovery->previous($this->service(0)));
            self::assertSame([], $this->discovery->previous($this->service(1)));
        }
    }

    /** A newly discovered name matching two selectors cannot replace a complete manual snapshot. */
    public function testAmbiguousReplacement(): void
    {
        $service = $this->service(0);
        $this->discovery->operations($service, refresh: true);
        $this->fixtures->largeCatalog = true;
        $rules = new DiscoveryOptions(0, ['item_*' => new Policy(), 'item_1' => new Policy(held: true)]);
        $candidate = new Connection(
            'git',
            'git',
            'git',
            $service->server,
            new Policy(),
            [],
            $service->credential,
            $rules,
        );
        try {
            $this->discovery->operations($candidate, refresh: true);
            self::fail('Discovery published an ambiguous listing.');
        } catch (ToolFailure $error) {
            self::assertSame('ambiguous_tool_selection', $error->getMessage());
        }
        self::assertCount(2, $this->discovery->previous($service));
    }

    /** Do not use a previous snapshot if it disappeared while waiting for the refresh. */
    public function testWithdrawnListing(): void
    {
        $service = $this->service(0, 1);
        $this->discovery->operations($service, refresh: true);
        $this->clock->sleep(61);
        $this->fixtures->onRequest = function (): void {
            $this->cache->clear();
        };
        $this->fixtures->failSecondPage = true;
        $this->expectException(ToolFailure::class);
        $this->discovery->operations($service, refresh: true);
    }

    /** Concurrent publication of an older version cannot overwrite a successful rotation. */
    public function testConcurrentRefresh(): void
    {
        $this->discovery->operations($this->service(0), refresh: true);
        $this->fixtures->onRequest = function (): void {
            $this->fixtures->onRequest = null;
            try {
                $this->discovery->operations($this->service(0), refresh: true);
                self::fail('Two versions acquired the same publication lock.');
            } catch (ToolFailure $error) {
                self::assertSame('discovery_in_progress', $error->getMessage());
            }
        };
        $this->discovery->operations($this->service(1), refresh: true);
        self::assertSame([], $this->discovery->previous($this->service(0)));
        self::assertCount(2, $this->discovery->previous($this->service(1)));
    }

    /** Optionally simulate an authentication refusal from the replacement destination. */
    private function discovery(bool $deny): Discovery
    {
        $http = $this->fixtures->client();
        if ($deny) {
            $http->setResponseFactory(new MockResponse('', ['http_code' => 403]));
        }

        return new Discovery(
            new McpUpstream($http),
            new OpenApiUpstream($http),
            $this->cache,
            new LockFactory(new InMemoryStore()),
            $this->clock
        );
    }

    /** Use synthetic rotating credentials and a stable service ID. */
    private function service(int $version, int $minutes = 0, string $id = 'git'): Connection
    {
        return new Connection(
            $id,
            $id,
            $id,
            'https://git.example.org/mcp',
            new Policy(),
            [],
            'secret-value-' . $version,
            new DiscoveryOptions($minutes, [])
        );
    }
}
