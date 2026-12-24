<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Configuration\UpdateSettings;
use App\Update\UpdateFeed;
use App\Update\UpdateNotice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Simulate public checks with no external traffic or wall-clock sleeps. */
final class UpdateFeedTest extends TestCase
{
    private const SOURCE = 'https://updates.example.org/versions.json';
    private const TAG = 'W/"first"';
    private MockClock $clock;
    private MockHttpClient $http;
    private UpdateFeed $feed;
    private UpdateSettings $settings;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->http = new MockHttpClient();
        $this->settings = new UpdateSettings(source: self::SOURCE);
        $this->feed = new UpdateFeed(
            $this->http,
            new ArrayAdapter(clock: $this->clock),
            new LockFactory(new InMemoryStore()),
            $this->clock
        );
    }

    /** The optional request uses only feed metadata. Do not replay an invalid entity tag. */
    public function testRequest(): void
    {
        $first = new MockResponse(self::document(), ['response_headers' => ['ETag: *']]);
        $second = new MockResponse(self::document());
        $this->http->setResponseFactory([$first, $second]);
        foreach ([false, true] as $manual) {
            $disabled = $this->feed->get(new UpdateSettings(enabled: false), '0.1.3-dev', 'dev', $manual);
            self::assertNull($disabled->notice);
            self::assertNull($disabled->checkedAt);
        }
        self::assertSame(0, $this->http->getRequestsCount());
        self::assertNotNull($this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice);
        self::assertSame(self::SOURCE . '?check=Asterism__v0.1.3-dev', $first->getRequestUrl());
        self::assertSame('GET', $first->getRequestMethod());
        $options = $first->getRequestOptions();
        self::assertSame(0, $options['max_redirects']);
        self::assertEquals(2, $options['max_duration']);
        self::assertFalse($options['buffer']);
        self::assertArrayNotHasKey('authorization', $options['normalized_headers']);
        self::assertArrayNotHasKey('cookie', $options['normalized_headers']);
        $this->clock->sleep(28_800);
        self::assertNotNull($this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice);
        self::assertArrayNotHasKey('if-none-match', $second->getRequestOptions()['normalized_headers']);
    }

    /** Revalidation renews the interval, and a later replacement clears the previous validator. */
    public function testConditionalRequests(): void
    {
        $first = new MockResponse(self::document(), ['response_headers' => ['ETag: ' . self::TAG]]);
        $unchanged = new MockResponse('', ['http_code' => 304]);
        $changed = new MockResponse(self::document('2.0.0'));
        $last = new MockResponse(self::document('2.0.0'));
        $this->http->setResponseFactory([$first, $unchanged, $changed, $last]);
        $original = $this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice;
        self::assertEquals(new UpdateNotice('1.0.0', 'Notes', null), $original);
        $this->clock->sleep(28_799);
        self::assertEquals($original, $this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice);
        self::assertSame(1, $this->http->getRequestsCount());

        $this->clock->sleep(1);
        self::assertEquals($original, $this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice);
        self::assertContains('If-None-Match: ' . self::TAG, $unchanged->getRequestOptions()['headers']);
        self::assertEquals($original, $this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice);
        self::assertSame(2, $this->http->getRequestsCount());
        $this->clock->sleep(28_800);
        self::assertEquals(
            new UpdateNotice('2.0.0', 'Notes', null),
            $this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice
        );
        self::assertContains('If-None-Match: ' . self::TAG, $changed->getRequestOptions()['headers']);
        $this->clock->sleep(28_800);
        $this->feed->get($this->settings, '0.1.3-dev', 'dev');
        self::assertArrayNotHasKey('if-none-match', $last->getRequestOptions()['normalized_headers']);
    }

    /** A changed interval takes effect immediately, while different URLs never share a snapshot. */
    public function testConfigurationChanges(): void
    {
        $first = new MockResponse(self::document(), ['response_headers' => ['ETag: ' . self::TAG]]);
        $other = new MockResponse('', ['http_code' => 503]);
        $this->http->setResponseFactory([$first, $other, new MockResponse(self::document('2.0.0'))]);
        self::assertNotNull($this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice);
        $disabled = new UpdateSettings(enabled: false, source: self::SOURCE);
        self::assertNull($this->feed->get($disabled, '0.1.3-dev', 'dev', manual: true)->notice);
        $custom = new UpdateSettings(source: self::SOURCE . '?other=1&check=old');
        self::assertNull($this->feed->get($custom, '0.1.3-dev', 'dev')->notice);
        self::assertSame(self::SOURCE . '?other=1&check=Asterism__v0.1.3-dev', $other->getRequestUrl());
        self::assertArrayNotHasKey('if-none-match', $other->getRequestOptions()['normalized_headers']);
        $this->clock->sleep(60);
        $short = new UpdateSettings(interval: 1, source: self::SOURCE);
        self::assertEquals(
            new UpdateNotice('2.0.0', 'Notes', null),
            $this->feed->get($short, '0.1.3-dev', 'dev')->notice
        );
        self::assertSame(3, $this->http->getRequestsCount());
    }

    /** Failed refreshes keep the last valid data and validator, and retries wait five minutes. */
    #[DataProvider('failedRefreshes')]
    public function testFailureFallback(MockResponse $failure): void
    {
        $first = new MockResponse(self::document(), ['response_headers' => ['ETag: ' . self::TAG]]);
        $retry = new MockResponse(self::document('2.0.0'));
        $this->http->setResponseFactory([$first, $failure, $retry]);
        $snapshot = $this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice;
        $this->clock->sleep(28_800);
        $failed = $this->feed->get($this->settings, '0.1.3-dev', 'dev');
        self::assertEquals($snapshot, $failed->notice);
        self::assertNull($failed->checkedAt);
        $this->clock->sleep(299);
        self::assertEquals($snapshot, $this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice);
        self::assertSame(2, $this->http->getRequestsCount());
        $this->clock->sleep(1);
        self::assertEquals(
            new UpdateNotice('2.0.0', 'Notes', null),
            $this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice
        );
        self::assertContains('If-None-Match: ' . self::TAG, $retry->getRequestOptions()['headers']);
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function failedRefreshes(): iterable
    {
        $data = self::document('1.5.0');
        yield 'redirect' => [new MockResponse(
            $data,
            ['http_code' => 302, 'response_headers' => ['Location: https://other.example.org']]
        )];
        yield 'missing endpoint' => [new MockResponse('{"schema":1,"projects":{}}', ['http_code' => 404])];
        yield 'unrelated error' => [new MockResponse(
            '{"schema":1,"projects":{},"error":"unknown_project"}',
            ['http_code' => 404]
        )];
        yield 'wrong project' => [new MockResponse(
            '{"schema":1,"projects":{"other":{"project":"Other","active":false}}}'
        )];
        yield 'bad JSON' => [new MockResponse('{', ['response_headers' => ['ETag: "bad"']])];
        yield 'invalid document' => [new MockResponse('{"schema":999}')];
        yield 'HTML with HTTP 200' => [new MockResponse('<!DOCTYPE html><title>versions</title>')];
        yield 'partial response' => [new MockResponse($data, ['http_code' => 206])];
        yield 'connection lost' => [new MockResponse([$data, new TransportException('Private diagnostic')])];
        yield 'too large' => [new MockResponse([$data, str_repeat(' ', 2_097_153 - strlen($data))])];
    }

    /** A cold failure also backs off, never longer than the configured refresh interval. */
    public function testColdOutage(): void
    {
        $data = self::document();
        $limit = new MockResponse([$data, str_repeat(' ', 2_097_152 - strlen($data))]);
        $this->http->setResponseFactory([new MockResponse('', ['http_code' => 304]), $limit]);
        $settings = new UpdateSettings(interval: 1, source: self::SOURCE);
        self::assertNull($this->feed->get($settings, '0.1.3-dev', 'dev')->notice);
        self::assertNull($this->feed->get($settings, '0.1.3-dev', 'dev')->notice);
        self::assertSame(1, $this->http->getRequestsCount());
        $this->clock->sleep(60);
        self::assertNotNull($this->feed->get($settings, '0.1.3-dev', 'dev')->notice);
    }

    /** Simulate a competing page load while a request owns the refresh lock. */
    public function testConcurrentRefresh(): void
    {
        $this->http->setResponseFactory(new MockResponse(self::document()));
        $snapshot = $this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice;
        $this->clock->sleep(28_800);
        $this->http->setResponseFactory(function () use ($snapshot): MockResponse {
            self::assertEquals($snapshot, $this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice);

            return new MockResponse(self::document('2.0.0'));
        });
        self::assertEquals(
            new UpdateNotice('2.0.0', 'Notes', null),
            $this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice
        );
        self::assertSame(2, $this->http->getRequestsCount());
    }

    /** Changing either the version or the channel requires a separate result and ETag. */
    public function testCheckIsolation(): void
    {
        $first = new MockResponse(self::document(), ['response_headers' => ['ETag: ' . self::TAG]]);
        $current = new MockResponse('{"schema":1,"projects":{}}');
        $stable = new MockResponse(
            '{"schema":1,"projects":{},"error":"unknown_or_unpublished_channel"}',
            ['http_code' => 404]
        );
        $this->http->setResponseFactory([$first, $current, $stable]);

        self::assertNull($this->feed->get($this->settings, 'invalid', 'dev')->notice);
        self::assertNull($this->feed->get($this->settings, '0.1.3', 'invalid&x')->notice);
        self::assertNotNull($this->feed->get($this->settings, '0.1.3-dev', 'dev')->notice);
        self::assertNull($this->feed->get($this->settings, '1.0.0-dev', 'dev')->notice);
        self::assertNull($this->feed->get($this->settings, '1.0.0', 'stable')->notice);
        self::assertSame(self::SOURCE . '?check=Asterism__v1.0.0-dev', $current->getRequestUrl());
        self::assertSame(self::SOURCE . '?check=Asterism__v1.0.0', $stable->getRequestUrl());
        self::assertArrayNotHasKey('if-none-match', $current->getRequestOptions()['normalized_headers']);
        $this->clock->sleep(301);
        self::assertNull($this->feed->get($this->settings, '1.0.0-dev', null)->notice);
        self::assertNull($this->feed->get($this->settings, '1.0.0-dev', '')->notice);
        self::assertNotNull($this->feed->get($this->settings, '0.1.3', 'dev')->notice);
        self::assertSame(3, $this->http->getRequestsCount());
    }

    /** Empty results replace withdrawn releases and still support conditional requests. */
    #[TestWith([200, '{"schema":1,"projects":{}}'])]
    #[TestWith([404, '{"schema":1,"projects":{},"error":"unknown_or_unpublished_channel"}'])]
    public function testEmptyResult(int $status, string $body): void
    {
        $empty = new MockResponse($body, ['http_code' => $status, 'response_headers' => ['ETag: ' . self::TAG]]);
        $same = new MockResponse('', ['http_code' => 304]);
        $this->http->setResponseFactory([new MockResponse(self::document()), $empty, $same]);
        self::assertNotNull($this->feed->get($this->settings, '0.1.3', 'dev')->notice);
        $this->clock->sleep(28_800);
        self::assertNull($this->feed->get($this->settings, '0.1.3', 'dev')->notice);
        $this->clock->sleep(28_800);
        $unchanged = $this->feed->get($this->settings, '0.1.3', 'dev');
        self::assertNull($unchanged->notice);
        self::assertSame($this->clock->now()->getTimestamp(), $unchanged->checkedAt);
        self::assertContains('If-None-Match: ' . self::TAG, $same->getRequestOptions()['headers']);
        $this->clock->sleep(301);
        self::assertNull($this->feed->get($this->settings, '0.1.3', 'dev')->notice);
        self::assertSame(3, $this->http->getRequestsCount());
    }

    /** Return a complete single-version fixture without timestamps or commit IDs. */
    private static function document(string $version = '1.0.0'): string
    {
        $release = ['id' => 'one', 'version' => $version];

        return json_encode(['schema' => 1, 'projects' => ['release-project' => [
            'project' => 'Asterism', 'active' => true, 'latest' => ['dev' => $release + ['changelog' => 'Notes']],
        ]]], JSON_THROW_ON_ERROR);
    }
}
