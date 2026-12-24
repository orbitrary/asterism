<?php

declare(strict_types=1);

namespace App\Storage;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/** Inspect one bounded batch per request without waiting for a writer. */
final readonly class VaultCleanup
{
    public function __construct(private Vault $vault, private LoggerInterface $logger)
    {
    }

    /** Do not disclose storage details when background maintenance fails. */
    #[AsEventListener]
    public function __invoke(TerminateEvent $event): void
    {
        try {
            $this->vault->cleanup();
        } catch (StorageFailure) {
            $this->logger->warning('Asterism vault cleanup failed.');
        }
    }
}
