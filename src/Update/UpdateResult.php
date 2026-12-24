<?php

declare(strict_types=1);

namespace App\Update;

/** A cached notice can remain visible when the latest check was unsuccessful. */
final readonly class UpdateResult
{
    /** A null timestamp means the release service could not confirm the result. */
    public function __construct(public ?UpdateNotice $notice, public ?int $checkedAt = null)
    {
    }
}
