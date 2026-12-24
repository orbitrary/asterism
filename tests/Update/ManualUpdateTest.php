<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Configuration\UpdateSettings;
use App\Update\UpdateFeed;
use App\Update\UpdateResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Simulate visitors sharing a single update cache and refresh lock. */
final class ManualUpdateTest extends TestCase
{
    private const EMPTY = '{"schema":1,"projects":{}}';

    private MockClock $clock;
    private MockHttpClient $http;
    private UpdateFeed $feed;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->http = new MockHttpClient();
        $this->feed = new UpdateFeed(
            $this->http,
            new ArrayAdapter(clock: $this->clock),
            new LockFactory(new InMemoryStore()),
            $this->clock
        );
    }

    /** The first click revalidates even a recent automatic result and restarts the eight-hour interval. */
    public function testManualRefresh(): void
    {
        $first = new MockResponse(self::EMPTY, ['response_headers' => ['ETag: "empty"']]);
        $release = self::release();
        $this->http->setResponseFactory([$first, $release, new MockResponse(self::EMPTY)]);

        self::assertNull($this->check(manual: false)->notice);
        $this->clock->sleep(1);
        $updated = $this->check();
        self::assertSame('1.0.0', $updated->notice?->version);
        self::assertSame($this->clock->now()->getTimestamp(), $updated->checkedAt);
        self::assertContains('If-None-Match: "empty"', $release->getRequestOptions()['headers']);

        $this->clock->sleep(29);
        self::assertEquals($updated, $this->check());
        $this->clock->sleep(28_800 - 30);
        self::assertEquals($updated, $this->check(manual: false));
        self::assertSame(2, $this->http->getRequestsCount());
        $this->clock->sleep(1);
        self::assertNull($this->check(manual: false)->notice);
        self::assertSame(3, $this->http->getRequestsCount());
    }

    /** A failed click preserves the previous notice and ETag, and waits 30 seconds before another manual try. */
    public function testFailureAndRetry(): void
    {
        $retry = new MockResponse('', ['http_code' => 304]);
        $this->http->setResponseFactory([self::release(), new MockResponse('', ['http_code' => 503]), $retry]);
        $original = $this->check(manual: false);
        $failed = $this->check();
        self::assertNull($failed->checkedAt);
        self::assertEquals($original->notice, $failed->notice);
        $this->clock->sleep(29);
        self::assertEquals($failed, $this->check());
        self::assertSame(2, $this->http->getRequestsCount());
        $this->clock->sleep(1);
        $fresh = $this->check();
        self::assertSame($this->clock->now()->getTimestamp(), $fresh->checkedAt);
        self::assertEquals($original->notice, $fresh->notice);
        self::assertContains('If-None-Match: "release"', $retry->getRequestOptions()['headers']);
    }

    /** Different channels, builds and sources do not share the manual refresh window. */
    public function testSeparateChecks(): void
    {
        $this->http->setResponseFactory(static fn (): MockResponse => new MockResponse(self::EMPTY));
        $settings = new UpdateSettings();
        $other = new UpdateSettings(source: 'https://updates.example.org/versions.json');
        $this->check();
        $this->feed->get($settings, '0.1.8-dev', 'stable', manual: true);
        $this->feed->get($settings, '0.1.9-dev', 'dev', manual: true);
        $this->feed->get($other, '0.1.8-dev', 'dev', manual: true);
        $this->check();
        self::assertSame(4, $this->http->getRequestsCount());
    }

    /** An in-flight check prevents another click from starting a second request. */
    public function testConcurrentRefresh(): void
    {
        $this->http->setResponseFactory([self::release(), function (): MockResponse {
            static $entered = false;
            self::assertFalse($entered);
            $entered = true;
            self::assertSame('1.0.0', $this->check()->notice?->version);

            return new MockResponse(self::EMPTY);
        }]);

        self::assertNotNull($this->check(manual: false)->notice);
        self::assertNull($this->check()->notice);
        self::assertSame(2, $this->http->getRequestsCount());
    }

    /** All requests represent the same installation. */
    private function check(bool $manual = true): UpdateResult
    {
        return $this->feed->get(new UpdateSettings(), '0.1.8-dev', 'dev', manual: $manual);
    }

    /** One available update with a validator for subsequent conditional requests. */
    private static function release(): JsonMockResponse
    {
        return new JsonMockResponse(['schema' => 1, 'projects' => ['dbce7bc7024007af8beb11b5f7f2a4d7' => [
            'project' => 'MOSAIC', 'active' => true, 'latest' => ['dev' => ['version' => '1.0.0']],
        ]]], ['response_headers' => ['ETag: "release"']]);
    }
}
