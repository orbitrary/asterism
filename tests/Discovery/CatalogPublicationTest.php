<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Catalog\DiscoveryOptions;
use App\Catalog\OpenApiSource;
use App\Discovery\CatalogSlot;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Gateway\ToolFailure;
use App\Tests\Fixtures\Upstreams;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** A change in the refresh schedule must preserve both the listing and its original age. */
final class CatalogPublicationTest extends TestCase
{
    private MockClock $clock;
    private ArrayAdapter $cache;
    private LockFactory $locks;
    private MockHttpClient $http;
    private Principal $caller;

    /** Use a controllable clock for durable manual listings. */
    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->cache = new ArrayAdapter(clock: $this->clock);
        $this->locks = new LockFactory(new InMemoryStore());
        $this->http = (new Upstreams($this->clock))->client();
        $this->caller = new Principal('alex', 'alex', []);
    }

    /** Interval metadata on old listings cannot cause a refresh or a write. */
    #[TestWith([0, false])]
    #[TestWith([60, false])]
    #[TestWith([0, true])]
    public function testIntervalIgnored(int $minutes, bool $legacy): void
    {
        $discovery = $this->discovery($this->cache);
        $discovery->operations($this->weather(1), $this->caller, refresh: true);
        $updated = $this->weather($minutes);
        $key = (new CatalogSlot($updated, $this->caller))->key;
        if ($legacy) {
            $item = $this->cache->getItem($key);
            $old = $item->get();
            $old['interval'] = 1;
            $this->cache->save($item->set($old)->expiresAfter(null));
        }
        $this->clock->sleep(30);
        $original = $this->cache->getItem($key)->get();
        $discovery->operations($updated, $this->caller, dryRun: true);
        $lock = $this->locks->createLock($key);
        self::assertTrue($lock->acquire());
        self::assertCount(1, $discovery->operations($updated, $this->caller));
        $lock->release();
        self::assertEquals($original, $this->cache->getItem($key)->get());

        $discovery->operations($updated, $this->caller);
        $this->clock->sleep(331);
        self::assertCount(1, $discovery->operations($updated, $this->caller));
        self::assertSame(1, $this->http->getRequestsCount());

        $this->clock->sleep(3600 - 361);
        $discovery->operations($updated, $this->caller);
        self::assertSame(1, $this->http->getRequestsCount());
    }

    /** A missing listing never initiates an upstream request, even with a legacy interval. */
    public function testColdListing(): void
    {
        $discovery = $this->discovery($this->cache);
        try {
            $discovery->operations($this->weather(1), $this->caller);
            self::fail('Unpublished listing accepted.');
        } catch (ToolFailure $error) {
            self::assertSame('discovery_required', $error->getMessage());
            self::assertSame(0, $this->http->getRequestsCount());
        }
    }

    /** Previewing a new specification cannot overwrite a published listing. */
    public function testFailedPreview(): void
    {
        $discovery = $this->discovery($this->cache);
        $discovery->operations($this->weather(1), $this->caller, refresh: true);
        $this->http->setResponseFactory(static fn () => new MockResponse('', ['http_code' => 503]));
        $updated = $this->weather(2);
        $this->clock->sleep(86400);
        try {
            $discovery->operations($updated, $this->caller, refresh: true, dryRun: true);
            self::fail('The failed preview was accepted.');
        } catch (ToolFailure) {
            self::assertCount(1, $discovery->operations($updated, $this->caller));
            self::assertSame(2, $this->http->getRequestsCount());
        }
    }

    /** An explicit refresh cannot report publication if storage refuses the replacement. */
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testFailedWrite(bool $warm, bool $throws): void
    {
        $service = $this->weather(0);
        if ($warm) {
            $this->discovery($this->cache)->operations($service, $this->caller, refresh: true);
        }
        $broken = $this->createStub(CacheItemPoolInterface::class);
        $broken->method('getItem')->willReturnCallback($this->cache->getItem(...));
        if ($throws) {
            $broken->method('save')->willThrowException(new CacheException('unavailable'));
        } else {
            $broken->method('save')->willReturn(false);
        }
        $discovery = $this->discovery($broken);
        $before = $discovery->previous($service, $this->caller);
        self::assertCount(1, $discovery->operations($service, $this->caller, refresh: true, dryRun: true));
        try {
            $discovery->operations($service, $this->caller, refresh: true);
            self::fail('Reported success after a failed cache write.');
        } catch (ToolFailure $error) {
            self::assertSame(503, $error->status);
            self::assertSame('discovery_cache_failure', $error->getMessage());
        }
        self::assertEquals($before, $discovery->previous($service, $this->caller));
    }

    /** Share the transport and publication lock across simulated requests. */
    private function discovery(CacheItemPoolInterface $cache): Discovery
    {
        return new Discovery(
            new McpUpstream($this->http),
            new OpenApiUpstream($this->http),
            $cache,
            $this->locks,
            $this->clock,
        );
    }

    /** Only the configured refresh interval changes between requests. */
    private function weather(int $minutes): Connection
    {
        return new Connection(
            'weather',
            'Weather',
            'wt',
            'https://weather.example.org',
            new Policy(),
            [],
            null,
            new DiscoveryOptions($minutes, false, []),
            new OpenApiSource('/openapi.json')
        );
    }
}
