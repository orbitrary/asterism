<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Access\Policy;
use App\Workflow\Workflow;

/** A named operation with a public input contract and a private execution mapping. */
final readonly class Operation
{
    /** @param array<string, mixed> $schema */
    public function __construct(
        public string $name,
        public string $description,
        public array $schema,
        public Policy $policy,
        public string $upstreamName,
        public ?string $method = null,
        public ?string $path = null,
        public ?HttpMapping $mapping = null,
        public ?Workflow $workflow = null,
        public ?ArgumentBinding $binding = null,
    ) {
    }
}
