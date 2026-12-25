<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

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
    private Principal $alex;

    /** Use one cache and lock store across simulated requests. */
    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->fixtures = new Upstreams($this->clock);
        $this->cache = new ArrayAdapter();
        $this->discovery = $this->discovery(false);
        $this->alex = new Principal('alex', 'alex', []);
    }

    /** Personal slots are isolated by issuer and subject. Shared slots ignore callers and their groups. */
    #[TestWith([0, false])]
    #[TestWith([1, false])]
    #[TestWith([0, true])]
    public function testRotation(int $minutes, bool $shared): void
    {
        $other = new Principal('alex', 'alex', [], 'another-issuer');
        $original = $this->service(0, $minutes, $shared);
        $second = $this->service(0, $minutes, $shared, 'two');
        $this->discovery->operations($original, $other, refresh: true);
        $this->discovery->operations($second, $this->alex, refresh: true);
        $this->discovery->operations($original, $this->alex, refresh: true);
        $expected = $shared ? 2 : 3;
        for ($version = 1; $version <= 12; ++$version) {
            $new = $this->service($version, $minutes, $shared);
            self::assertSame([], $this->discovery->previous($new, $this->alex));
            self::assertCount(2, $this->discovery->operations($new, $this->alex, refresh: true));
        }
        self::assertCount($expected, array_filter($this->cache->getValues()));
        self::assertSame([], $this->discovery->previous($original, $this->alex));
        $requests = $this->fixtures->requests;
        $this->discovery->operations($shared ? $new : $original, $other);
        $this->discovery->operations($second, $this->alex);
        self::assertSame($requests, $this->fixtures->requests);
        self::assertStringNotContainsString('secret-value', serialize($this->cache->getValues()));
    }

    /** A role change must replace a personal manual listing before the caller can see the new data. */
    public function testGroups(): void
    {
        $service = $this->service(0);
        $editor = new Principal('alex', 'alex', ['editors']);
        $this->discovery->operations($service, $this->alex, refresh: true);
        self::assertSame([], $this->discovery->previous($service, $editor));
        $this->fixtures->largeCatalog = true;
        self::assertCount(1001, $this->discovery->operations($service, $editor, refresh: true));
        self::assertSame([], $this->discovery->previous($service, $this->alex));
        $this->clock->sleep(90 * 86400);
        $requests = $this->fixtures->requests;
        self::assertCount(1001, $this->discovery->operations($service, $editor));
        self::assertSame($requests, $this->fixtures->requests);
        self::assertCount(1, array_filter($this->cache->getValues()));
    }

    /** Neither a preview nor a failed replacement can erase or reuse another context's snapshot. */
    public function testRefusedReplacement(): void
    {
        $this->discovery->operations($this->service(0), $this->alex, refresh: true);
        $original = $this->cache->getValues();
        $this->discovery->candidates($this->service(1), $this->alex);
        self::assertSame($original, $this->cache->getValues());
        try {
            $this->discovery(true)->operations($this->service(1), $this->alex, refresh: true);
            self::fail('The previous identity was used after refusal.');
        } catch (ToolFailure $error) {
            self::assertTrue($error->accessDenied);
            self::assertCount(2, $this->discovery->previous($this->service(0), $this->alex));
            self::assertSame([], $this->discovery->previous($this->service(1), $this->alex));
        }
    }

    /** A newly discovered name matching two selectors cannot replace a complete manual snapshot. */
    public function testAmbiguousReplacement(): void
    {
        $service = $this->service(0);
        $this->discovery->operations($service, $this->alex, refresh: true);
        $this->fixtures->largeCatalog = true;
        $rules = new DiscoveryOptions(0, false, ['item_*' => new Policy(), 'item_1' => new Policy(held: true)]);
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
            $this->discovery->operations($candidate, $this->alex, refresh: true);
            self::fail('Discovery published an ambiguous listing.');
        } catch (ToolFailure $error) {
            self::assertSame('ambiguous_tool_selection', $error->getMessage());
        }
        self::assertCount(2, $this->discovery->previous($service, $this->alex));
    }

    /** Do not use a previous snapshot if it disappeared while waiting for the refresh. */
    public function testWithdrawnListing(): void
    {
        $service = $this->service(0, 1);
        $this->discovery->operations($service, $this->alex, refresh: true);
        $this->clock->sleep(61);
        $this->fixtures->onRequest = function (): void {
            $this->cache->clear();
        };
        $this->fixtures->failSecondPage = true;
        $this->expectException(ToolFailure::class);
        $this->discovery->operations($service, $this->alex, refresh: true);
    }

    /** Concurrent publication of an older version cannot overwrite a successful rotation. */
    public function testConcurrentRefresh(): void
    {
        $this->discovery->operations($this->service(0), $this->alex, refresh: true);
        $this->fixtures->onRequest = function (): void {
            $this->fixtures->onRequest = null;
            try {
                $this->discovery->operations($this->service(0), $this->alex, refresh: true);
                self::fail('Two versions acquired the same publication lock.');
            } catch (ToolFailure $error) {
                self::assertSame('discovery_in_progress', $error->getMessage());
            }
        };
        $this->discovery->operations($this->service(1), $this->alex, refresh: true);
        self::assertSame([], $this->discovery->previous($this->service(0), $this->alex));
        self::assertCount(2, $this->discovery->previous($this->service(1), $this->alex));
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
    private function service(int $version, int $minutes = 0, bool $shared = false, string $id = 'git'): Connection
    {
        return new Connection(
            $id,
            $id,
            $id,
            'https://git.example.org/mcp',
            new Policy(),
            [],
            'secret-value-' . $version,
            new DiscoveryOptions($minutes, $shared, [])
        );
    }
}
