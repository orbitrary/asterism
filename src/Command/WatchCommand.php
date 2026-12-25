<?php

declare(strict_types=1);

namespace App\Command;

use App\Admin\ChangeWatcher;
use App\Configuration\Settings;
use App\Logging\EventLog;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** Poll the same configured document on quiet hosts, independently of incoming gateway traffic. */
#[AsCommand(name: 'asterism:watch', description: 'Watch the configured definitions file until polling is disabled.')]
final readonly class WatchCommand
{
    public function __construct(
        private Settings $settings,
        private ChangeWatcher $watcher,
        private EventLog $events,
        private ClockInterface $clock,
    ) {
    }

    /** Keep watching after an invalid revision so that the next corrected revision can be applied. */
    public function __invoke(
        OutputInterface $output,
        #[Option('Check the current interval once and exit.')] bool $once = false,
    ): int {
        while (($seconds = (int) $this->settings->values()['ASTERISM_WATCH_SECONDS']) > 0) {
            try {
                $this->watcher->poll();
            } catch (\Throwable) {
                $this->events->record('sync', 'import_failed');
                $output->writeln('Import failed. The previous definitions are still active.');
                if ($once) {
                    return Command::FAILURE;
                }
            }
            if ($once) {
                return Command::SUCCESS;
            }
            $this->clock->sleep($seconds);
        }
        $output->writeln('File watching is disabled.');

        return Command::SUCCESS;
    }
}
