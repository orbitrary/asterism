<?php

declare(strict_types=1);

namespace App\Command;

use App\Confirmation\Passwords;
use App\Storage\StorageFailure;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** Manage the independent browser confirmation password from a trusted console. */
final readonly class PasswordCommand
{
    private const OWNER = 'User ID from a Asterism confirmation request';

    public function __construct(private Passwords $passwords)
    {
    }

    /** Only a new user receives a password from this command. */
    #[AsCommand(name: 'asterism:password:issue', description: 'Issue the first confirmation password for a user.')]
    public function issue(#[Argument(self::OWNER)] string $id, OutputInterface $output): int
    {
        return $this->change('issue', $id, $output);
    }

    /** Reset an existing password and invalidate prior confirmations. */
    #[AsCommand(name: 'asterism:password:reset', description: 'Replace an existing confirmation password.')]
    public function reset(#[Argument(self::OWNER)] string $id, OutputInterface $output): int
    {
        return $this->change('reset', $id, $output);
    }

    /** Disable browser confirmations for this identity until a new password is issued. */
    #[AsCommand(name: 'asterism:password:revoke', description: 'Revoke an existing confirmation password.')]
    public function revoke(#[Argument(self::OWNER)] string $id, OutputInterface $output): int
    {
        return $this->change('revoke', $id, $output);
    }

    /** @param 'issue'|'reset'|'revoke' $action Never expose the previous password or verifier. */
    private function change(string $action, string $id, OutputInterface $output): int
    {
        try {
            if ('revoke' === $action) {
                $this->passwords->revoke($id);
                $output->writeln('Confirmation password revoked.');

                return Command::SUCCESS;
            }
            if ($output->isQuiet() || $output->isSilent()) {
                return Command::INVALID;
            }
            $password = 'issue' === $action ? $this->passwords->issue($id) : $this->passwords->reset($id);
        } catch (\DomainException | StorageFailure $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }
        $output->writeln('Store this password securely. It will only be shown once.');
        $output->writeln('Never give it to an agent. Enter it only on your Asterism confirmation page.');
        $output->writeln($password, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
