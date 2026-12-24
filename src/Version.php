<?php

declare(strict_types=1);

namespace App;

/** Share the shipped version across HTML, MCP and OpenAPI, including checkouts with older vendor metadata. */
final class Version
{
    /** Read the project version directly so a manual change takes effect without a reinstall. */
    public static function current(): string
    {
        $manifest = file_get_contents(__DIR__ . '/../composer.json');

        return json_decode($manifest, true, flags: JSON_THROW_ON_ERROR)['version'];
    }
}
