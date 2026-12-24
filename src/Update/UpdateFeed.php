<?php

declare(strict_types=1);

namespace App\Update;

use App\Configuration\UpdateSettings;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Share each public version check across visitors without forwarding caller credentials. */
final readonly class UpdateFeed
{
    private const MAX_BYTES = 2_097_152;
    private const RETRY_SECONDS = 300;
    private const MANUAL_SECONDS = 30;

    public function __construct(
        #[Autowire(service: 'asterism.upstream_client')] private HttpClientInterface $http,
        private CacheItemPoolInterface $cache,
        #[Autowire(lazy: true)] private LockFactory $locks,
        private ClockInterface $clock,
    ) {
    }

    /** Keep the last good notice available even while another request refreshes it. */
    public function get(
        UpdateSettings $settings,
        string $installed,
        ?string $channel,
        bool $manual = false,
    ): UpdateResult {
        $check = UpdateCheck::forBuild($installed, $channel);
        if (!$settings->enabled || null === $check) {
            return new UpdateResult(null);
        }

        $key = 'asterism.updates.' . hash('sha256', $settings->source . "\0" . $check->parameter());
        $interval = $settings->interval * 60;
        try {
            $previous = $this->cache->getItem($key)->get();
            if ($result = $this->cached($previous, $interval, $manual)) {
                return $result;
            }
            $lock = $this->locks->createLock($key, 10);
            if (!$lock->acquire()) {
                return new UpdateResult($previous['notice'] ?? null);
            }
            try {
                return $this->refresh($key, $settings->source, $interval, $check, $manual);
            } finally {
                $lock->release();
            }
        } catch (\Exception) {
            // A cache or lock backend failure must leave the public status page available.
            return new UpdateResult($previous['notice'] ?? null);
        }
    }

    /** Recheck under the lock in case another request has already published a result. */
    private function refresh(string $key, string $source, int $interval, UpdateCheck $check, bool $manual): UpdateResult
    {
        $item = $this->cache->getItem($key);
        $previous = $item->get();
        if ($result = $this->cached($previous, $interval, $manual)) {
            return $result;
        }

        $notice = $previous['notice'] ?? null;
        $etag = $previous['etag'] ?? null;
        try {
            [$notice, $etag] = $this->fetch($source, $check, $notice, $etag);
            $failed = false;
        } catch (ExceptionInterface | \UnexpectedValueException | \JsonException) {
            $failed = true;
        }

        $checked = $this->clock->now()->getTimestamp();
        $item->set([
            'checked' => $checked, 'failed' => $failed, 'manual' => $manual,
            'notice' => $notice, 'etag' => $etag,
        ]);
        $this->cache->save($item->expiresAfter($interval + 7 * 86400));

        return new UpdateResult($notice, $failed ? null : $checked);
    }

    /**
     * Only another manual check can satisfy a click, even just after an automatic refresh.
     *
     * @param array{checked: int, failed: bool, manual?: bool, notice: ?UpdateNotice, etag: ?string}|null $snapshot
     */
    private function cached(?array $snapshot, int $interval, bool $manual): ?UpdateResult
    {
        if (null === $snapshot || ($manual && !($snapshot['manual'] ?? false))) {
            return null;
        }

        $age = $this->clock->now()->getTimestamp() - $snapshot['checked'];
        $ttl = $snapshot['failed'] ? min($interval, self::RETRY_SECONDS) : $interval;
        if ($age < 0 || $age >= ($manual ? self::MANUAL_SECONDS : $ttl)) {
            return null;
        }

        return new UpdateResult($snapshot['notice'], $snapshot['failed'] ? null : $snapshot['checked']);
    }

    /** @return array{?UpdateNotice, ?string} An empty result can also be revalidated. */
    private function fetch(string $url, UpdateCheck $check, ?UpdateNotice $previous, ?string $etag): array
    {
        $headers = ['Accept' => 'application/json'];
        if (null !== $etag) {
            $headers['If-None-Match'] = $etag;
        }
        $response = $this->http->request('GET', $url, [
            'query' => ['check' => $check->parameter()],
            'headers' => $headers, 'max_redirects' => 0, 'timeout' => 2, 'max_duration' => 2, 'buffer' => false,
        ]);
        $status = $response->getStatusCode();
        if (304 === $status && null !== $etag) {
            return [$previous, $etag];
        }
        if (200 !== $status && 404 !== $status) {
            $response->cancel();
            throw new \UnexpectedValueException('Update feed unavailable.');
        }

        $tag = $response->getHeaders(false)['etag'][0] ?? '';
        $validator = preg_match('/\A(?:W\/)?"[\x21\x23-\x7e]{0,255}"\z/', $tag) ? $tag : null;

        return [$check->parse($this->read($response), $status), $validator];
    }

    /** Enforce the limit on decoded bytes even for compressed responses without a length header. */
    private function read(ResponseInterface $response): string
    {
        $json = '';
        foreach ($this->http->stream($response) as $chunk) {
            $json .= $chunk->getContent();
            if (strlen($json) > self::MAX_BYTES) {
                $response->cancel();
                throw new \UnexpectedValueException('Update feed too large.');
            }
        }

        return $json;
    }
}
