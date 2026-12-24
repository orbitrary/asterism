<?php

declare(strict_types=1);

namespace App\Workflow;

/** An ordered, statically checked list of steps. A missing output selects the last completed result. */
final readonly class Workflow
{
    public const MAX_DEPTH = 4;

    /** @param non-empty-list<\stdClass> $steps Validated definitions with unique, ordered IDs. */
    public function __construct(public array $steps, public mixed $output = null)
    {
    }
}
