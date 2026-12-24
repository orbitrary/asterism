<?php

declare(strict_types=1);

namespace App\Command;

use App\Storage\StorageFailure;
use App\Storage\Vault;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Rotate stored entries after installing a key ring containing the new key and all previous keys. */
#[AsCommand(
    name: 'asterism:vault:rotate',
    description: 'Verify vault records and encrypt previous-key entries with the first configured key.'
)]
final readonly class VaultRotateCommand
{
    public function __construct(private Vault $vault)
    {
    }

    /** Report only the count or a safe code. Keep all keys until the pass succeeds. */
    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $changed = $this->vault->rotate();
        } catch (StorageFailure $error) {
            $io->error('Vault rotation failed. Keep all keys and retry. ' . $error->getMessage());

            return Command::FAILURE;
        }
        $io->success(sprintf('Vault verified. Re-encrypted %d records.', $changed));

        return Command::SUCCESS;
    }
}
