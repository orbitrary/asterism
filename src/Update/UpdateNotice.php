<?php

declare(strict_types=1);

namespace App\Update;

/** One available build with the approved changes since the installed version. */
final readonly class UpdateNotice
{
    /** The changelog contains all intermediate releases as one Markdown document. */
    public function __construct(public string $version, public string $changelog, public ?string $download)
    {
    }
}
