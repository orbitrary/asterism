<?php

declare(strict_types=1);

namespace App\Admin;

use App\Configuration\DefinitionStore;
use App\Storage\Installation;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/** One bounded, atomic YAML or JSON file below an operator-owned exchange root. */
final readonly class ExchangeFiles
{
    public const MAX_BYTES = 16_777_216;

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private string $project,
        #[Autowire(env: 'default::ASTERISM_SYNC_ROOT')] private ?string $root = null,
    ) {
    }

    /** @param array<string,string> $settings Never let a browser choose arbitrary files on the server. */
    public function path(array $settings): string
    {
        $base = rtrim($this->root ?: $this->project . '/var/exchange', '/');
        $dir = trim($settings['ASTERISM_EXPORT_DIR']);
        $format = $settings['ASTERISM_EXPORT_FORMAT'];
        if (
            '' === $dir || !in_array($format, ['yaml', 'json'], true) || !str_starts_with($base, '/')
            || str_contains($dir, '..') || str_contains($base, '..') || is_link($base)
        ) {
            throw new \DomainException('sync_failed');
        }
        if (!$this->root) {
            Installation::directory($base);
        }
        if (realpath($base) !== $base || !is_dir($base) || str_starts_with($base . '/', $this->project . '/public/')) {
            throw new \DomainException('sync_failed');
        }
        if (str_starts_with($dir, $base . '/')) {
            $dir = substr($dir, strlen($base) + 1);
        }
        if ('.' !== $dir && $dir !== $base) {
            foreach (explode('/', $dir) as $part) {
                if (!preg_match('/\A[a-zA-Z0-9_-][a-zA-Z0-9_.-]{0,80}\z/', $part)) {
                    throw new \DomainException('sync_failed');
                }
                $base .= '/' . $part;
                if (
                    $base === $this->project . '/public' || is_link($base)
                    || (!is_dir($base) && !@mkdir($base, 0700)) || realpath($base) !== $base
                ) {
                    throw new \DomainException('sync_failed');
                }
            }
        }
        $file = "$base/asterism.$format";
        clearstatcache(true, $file);
        if (is_link($file) || (file_exists($file) && (!is_file($file) || stat($file)['nlink'] !== 1))) {
            throw new \DomainException('sync_failed');
        }

        return $file;
    }

    /** Refuse partial reads and oversized input before parsing. */
    public function read(string $path): string
    {
        $raw = @file_get_contents($path, length: self::MAX_BYTES + 1);
        if (false === $raw || '' === $raw || strlen($raw) > self::MAX_BYTES) {
            throw new \DomainException('sync_failed');
        }

        return $raw;
    }

    /** Keep empty objects distinct from empty lists and forbid YAML aliases and executable tags. */
    public static function decode(string $raw, bool $json = false): \stdClass
    {
        try {
            if (strlen($raw) <= self::MAX_BYTES) {
                $data = $json || json_validate($raw, 80)
                    ? json_decode($raw, depth: 80, flags: JSON_THROW_ON_ERROR)
                    : Yaml::parse($raw, Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_EXCEPTION_ON_ALIAS);
                if ($data instanceof \stdClass) {
                    return $data;
                }
            }
        } catch (\JsonException | \Symfony\Component\Yaml\Exception\ParseException) {
            // Parser messages can contain fragments of a private definition.
        }

        throw new \DomainException('invalid_definition');
    }

    /** Validate the round trip before publishing a replacement under the database writer lock. */
    public function write(string $path, \stdClass $definitions): string
    {
        $json = DefinitionStore::json($definitions);
        $options = JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
        $raw = str_ends_with($path, '.json')
            ? json_encode($definitions, $options) . "\n"
            : Yaml::dump($definitions, 24, 2, Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE
                | Yaml::DUMP_EXCEPTION_ON_INVALID_TYPE | Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
        if (strlen($raw) > self::MAX_BYTES || DefinitionStore::json(self::decode($raw)) !== $json) {
            throw new \DomainException('sync_failed');
        }
        $temp = @tempnam(dirname($path), '.asterism-');
        if (!$temp || dirname($temp) !== dirname($path)) {
            throw new \DomainException('sync_failed');
        }
        try {
            if (!@chmod($temp, 0600) || @file_put_contents($temp, $raw) !== strlen($raw) || !@rename($temp, $path)) {
                throw new \DomainException('sync_failed');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }

        return hash('sha256', $raw);
    }
}
