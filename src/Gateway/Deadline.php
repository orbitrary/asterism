<?php

declare(strict_types=1);

namespace App\Gateway;

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Share one time budget across lazy discovery and the requests that follow. */
#[Exclude]
final readonly class Deadline
{
    // HTTP transports can round a smaller remainder down to a zero millisecond timeout.
    private const MIN_SECONDS = 0.001;
    private float $end;
    private ClockInterface $clock;

    /** A nested operation may shorten its parent's budget. Both use the same clock. */
    public function __construct(
        ?ClockInterface $clock = null,
        private string $error = 'workflow_timeout',
        int $seconds = 30,
        ?self $parent = null,
    ) {
        $this->clock = $parent->clock ?? $clock ?? new MonotonicClock();
        $this->end = min($parent->end ?? INF, $this->now() + $seconds);
    }

    /** Communicate partial results after a transport consumes the remaining time. */
    public function expired(): bool
    {
        return $this->end - $this->now() < self::MIN_SECONDS;
    }

    /** Never start a request after expiry or extend an upstream's own shorter limit. */
    public function remaining(): float
    {
        $remaining = $this->end - $this->now();
        if ($remaining < self::MIN_SECONDS) {
            throw new ToolFailure($this->error, 504);
        }

        return min(10.0, $remaining);
    }

    /** Keep sub-second precision for HttpClient timeouts. */
    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
