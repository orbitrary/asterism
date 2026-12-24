<?php

declare(strict_types=1);

namespace App\Catalog;

/** An operator-selected path, with a content fingerprint for local specifications. */
final readonly class OpenApiSource
{
    public const MAX_BYTES = 2_097_152;

    public ?string $revision;

    /** Remote paths start with a slash and are always relative to the configured API base. */
    public function __construct(public string $location, public ?string $contents = null)
    {
        $this->revision = null === $contents ? null : hash('sha256', $contents);
    }
}
