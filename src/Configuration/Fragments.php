<?php

declare(strict_types=1);

namespace App\Configuration;

/** Collect reviewed fragments under one fixed directory. Each file contributes exactly one definition. */
final class Fragments
{
    public const DIRECTORY = 'asterism/fragments';

    /** @return list<string> Paths relative to the configuration root, sorted independently of filesystem order. */
    public static function files(string $directory): array
    {
        foreach (['asterism', self::DIRECTORY] as $folder) {
            $path = "$directory/$folder";
            if (is_link($path)) {
                throw new InvalidConfiguration("Linked configuration directory $folder.");
            }
            if (!file_exists($path)) {
                return [];
            }
            if (!is_dir($path) || !is_readable($path) || !is_executable($path)) {
                throw new InvalidConfiguration("Cannot read configuration directory $folder.");
            }
        }

        $files = [];
        try {
            foreach (new \DirectoryIterator($directory . '/' . self::DIRECTORY) as $entry) {
                $name = $entry->getFilename();
                if (str_starts_with($name, '.') || !in_array($entry->getExtension(), ['yml', 'yaml'], true)) {
                    continue;
                }
                if ($entry->isLink() || !$entry->isFile() || count($files) >= YamlFiles::MAX_DOCUMENTS) {
                    throw new InvalidConfiguration("Invalid or excessive configuration fragments at $name.");
                }
                $files[] = self::DIRECTORY . '/' . $name;
            }
        } catch (\UnexpectedValueException) {
            throw new InvalidConfiguration('Cannot read configuration fragments.');
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * Resolve service IDs after collecting every connection. Preserve the cached definitions for later reads.
     *
     * @param array<string, \stdClass> $parts Validated fragments keyed by filename.
     */
    public static function merge(\stdClass $root, array $parts): void
    {
        $extensions = [];
        foreach ($parts as $file => $part) {
            if (isset($part->service)) {
                $extensions[$file] = $part;
                continue;
            }
            $section = isset($part->connections) ? 'connections' : 'tools';
            if (count($root->$section) >= YamlFiles::MAX_ENTRIES) {
                throw new InvalidConfiguration("Too many entries in $section.");
            }
            $root->{$section}[] = $part->{$section}[0];
        }

        if (!$extensions) {
            return;
        }
        $indexes = array_flip(array_column($root->connections, 'id'));
        foreach ($extensions as $file => $part) {
            $index = $indexes[$part->service]
                ?? throw new InvalidConfiguration("$file: unknown fragment target $part->service.");
            $connection = clone $root->connections[$index];
            self::checkTarget($part, $connection->type, $file);
            if (count($connection->tools ?? []) >= YamlFiles::MAX_ENTRIES) {
                throw new InvalidConfiguration("$file: too many tools for $part->service.");
            }
            $connection->tools[] = $part->tools[0];
            $root->connections[$index] = $connection;
        }
    }

    /** Infer the tool schema before the service has been loaded. The schema checks every required field. */
    public static function inferredSection(\stdClass $data): string
    {
        $tool = is_array($data->tools ?? null) ? ($data->tools[0] ?? null) : null;

        return match (true) {
            isset($tool->method) => 'connection',
            isset($tool->steps) => 'virtual',
            default => 'discoverable',
        };
    }

    /** Recheck a validated service extension against the actual target on each reload. */
    public static function checkTarget(\stdClass $data, string $type, string $file = 'draft'): void
    {
        if (self::inferredSection($data) !== self::toolSection($type)) {
            throw new InvalidConfiguration("$file: tool does not match the $type connection $data->service.");
        }
    }

    /** Reuse one schema for each kind of connection, including included and attached tools. */
    public static function toolSection(string $type): string
    {
        return match ($type) {
            'http' => 'connection',
            'virtual' => 'virtual',
            'openapi', 'mcp' => 'discoverable',
            default => throw new InvalidConfiguration('Unknown connection type.'),
        };
    }
}
