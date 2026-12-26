<?php

declare(strict_types=1);

namespace App\Admin;

use App\Configuration\Settings;
use App\Logging\EventLog;
use App\Storage\Database;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/** Optional request-driven polling. A scheduler may also call sync.check on a quiet deployment. */
final readonly class ChangeWatcher
{
    public function __construct(
        private Settings $settings,
        private Database $db,
        private DefinitionSync $sync,
        private EventLog $events,
        private ClockInterface $clock,
    ) {
    }

    /** Never turn an already completed gateway operation into a retry. */
    #[AsEventListener]
    public function afterResponse(TerminateEvent $event): void
    {
        try {
            $this->poll();
        } catch (\Throwable) {
            $this->events->record('sync', 'import_failed');
        }
    }

    /** Reserve the next interval once across competing requests, including on invalid external input. */
    public function poll(): void
    {
        $interval = (int) $this->settings->values()['ASTERISM_WATCH_SECONDS'];
        $now = $this->clock->now()->getTimestamp();
        if ($interval <= 0 || (int) $this->db->get('watch.next') > $now) {
            return;
        }
        $due = $this->db->transaction(function () use ($now, $interval) {
            if ((int) $this->db->get('watch.next') > $now) {
                return false;
            }
            $this->db->put('watch.next', (string) ($now + $interval));

            return true;
        });
        if ($due && 'unchanged' !== $this->sync->import(true)) {
            $this->events->record('sync', 'imported');
        }
    }
}
