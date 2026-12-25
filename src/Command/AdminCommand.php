<?php

declare(strict_types=1);

namespace App\Command;

use App\Admin\Administration;
use App\Admin\ExchangeFiles;
use App\Configuration\InvalidConfiguration;
use App\Storage\StorageFailure;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** A trusted console uses the same validated actions as the browser and the administration API. */
#[AsCommand(name: 'asterism:admin', description: 'Manage accounts, settings, tools and synchronization.')]
final readonly class AdminCommand
{
    public function __construct(private Administration $admin)
    {
    }

    /** Read secrets from a private file or standard input, never a command-line argument. */
    public function __invoke(
        OutputInterface $output,
        #[Argument('Action name. Omit to list actions.')] ?string $action = null,
        #[Option('JSON or YAML object file. Use - for standard input.')] ?string $file = null,
    ): int {
        try {
            $data = new \stdClass();
            if (null !== $file) {
                if ('-' !== $file && !is_file($file)) {
                    throw new \DomainException('invalid_definition');
                }
                $path = '-' === $file ? 'php://stdin' : $file;
                $input = @file_get_contents($path, length: ExchangeFiles::MAX_BYTES + 1);
                $data = ExchangeFiles::decode($input ?: '');
            }
            $result = $action ? $this->admin->run($action, $data) : ['actions' => array_keys(Administration::ACTIONS)];
            $output->writeln(
                json_encode(
                    $result,
                    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
                ),
                OutputInterface::OUTPUT_RAW
            );

            return Command::SUCCESS;
        } catch (\DomainException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
        } catch (StorageFailure | \PDOException | InvalidConfiguration) {
            $output->writeln('Administration unavailable. Check storage and configuration.');
        }

        return Command::FAILURE;
    }
}
