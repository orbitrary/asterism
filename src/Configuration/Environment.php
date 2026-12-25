<?php

declare(strict_types=1);

namespace App\Configuration;

/** Resolve only whole, schema-checked references. Never accept incoming HTTP headers as secrets. */
final class Environment
{
    /** @param array<string,string> $settings Explicit managed values with environment overrides applied. */
    public static function secret(string $reference, #[\SensitiveParameter] array $settings = []): string
    {
        $name = substr($reference, 5, -2);
        if (str_starts_with($name, 'HTTP_')) {
            throw new InvalidConfiguration('HTTP request headers cannot supply environment references.');
        }
        $value = $settings[$name] ?? $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        if (!is_string($value) || '' === $value || strlen($value) > 16384 || preg_match('/[\x00\r\n]/', $value)) {
            throw new InvalidConfiguration("Missing or invalid environment variable $name.");
        }

        return $value;
    }
}
