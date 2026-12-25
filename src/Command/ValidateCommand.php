<?php

declare(strict_types=1);

namespace App\Command;

use App\Catalog\Connection;
use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\InvalidConfiguration;
use App\Discovery\OpenApi\Importer;
use App\Gateway\ToolFailure;
use App\Storage\StorageFailure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Validate a deployment locally without contacting upstream services. */
#[AsCommand(name: 'asterism:validate', description: 'Validate the gateway configuration and environment references.')]
final readonly class ValidateCommand
{
    public function __construct(private ConfigLoader $loader, private Importer $importer)
    {
    }

    /** Return a nonzero exit code for invalid deployments. */
    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $config = $this->validate($io);
        } catch (StorageFailure | \PDOException) {
            $io->error('Cannot read storage. Check the database driver, DSN, permissions and vault keys.');

            return Command::FAILURE;
        } catch (InvalidConfiguration $error) {
            $io->error($error->getMessage());

            return Command::FAILURE;
        }
        $io->success(sprintf('Valid configuration (%d connections).', count($config->connections)));

        return Command::SUCCESS;
    }

    /** Reuse one validated snapshot across all checks in a single doctor run. */
    public function validate(SymfonyStyle $io): GatewayConfig
    {
        $config = $this->loader->load();
        foreach ($config->connections as $service) {
            if (null !== $service->openApi?->contents) {
                $this->checkSpecification($service, $io);
            }
        }

        return $config;
    }

    /** Report skipped operations without printing untrusted input or disclosing credentials. */
    private function checkSpecification(Connection $service, SymfonyStyle $io): void
    {
        try {
            $tools = $this->importer->parse($service->openApi->contents, $service->secrets());
            $service->discovery->checkListing($tools, requireBoundTools: true);
            $skipped = 0;
            foreach ($tools as $tool) {
                if (isset($tool['error'])) {
                    $skipped += count($service->discovery->selectedNames($tool['name']));
                }
            }
        } catch (ToolFailure $error) {
            throw new InvalidConfiguration($service->openApi->location . ': ' . $error->getMessage());
        }

        if ($skipped) {
            $noun = 1 === $skipped ? 'operation' : 'operations';
            $io->warning("$service->id skipped $skipped $noun. Run asterism:discover with --report.");
        }
    }
}
