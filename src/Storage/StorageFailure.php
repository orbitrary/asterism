<?php

declare(strict_types=1);

namespace App\Storage;

/** Storage errors expose only a fixed code. Never attach keys, identifiers or filesystem errors. */
final class StorageFailure extends \RuntimeException
{
}
