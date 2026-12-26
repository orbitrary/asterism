<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Discovery\InputContract;
use App\Gateway\ToolFailure;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Check one configuration document without following includes or resolving environment variables. */
final class YamlDocument
{
    /** Use the installed schema for drafts and a single schema snapshot for all files in a request. */
    public static function schema(): string
    {
        return file_get_contents(__DIR__ . '/../../resources/asterism.schema.json');
    }

    /** @throws InvalidConfiguration if the YAML or any declared input contract is invalid */
    public static function parse(
        string $yaml,
        ?string $section = null,
        string $file = 'draft',
        ?string $schema = null,
    ): \stdClass {
        try {
            $data = Yaml::parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_EXCEPTION_ON_ALIAS);
        } catch (ParseException $error) {
            throw new InvalidConfiguration("$file: invalid YAML on line " . $error->getParsedLine() . '.');
        }
        return self::validate($data, $section, $file, $schema);
    }

    /** Validate the same schema for in-memory administration, JSON and YAML documents. */
    public static function validate(
        mixed $data,
        ?string $section = null,
        string $file = 'draft',
        ?string $schema = null,
    ): \stdClass {
        // YAML accepts non-finite numbers that JSON Schema and workflow arguments cannot represent.
        if (
            !$data instanceof \stdClass
            || false === json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        ) {
            throw new InvalidConfiguration("$file: expected a JSON-compatible YAML mapping.");
        }

        $rules = json_decode($schema ?? self::schema(), flags: JSON_THROW_ON_ERROR);
        if (null !== $section) {
            self::restrict($rules, $section, $data);
        }
        $error = (new Validator())->validate($data, $rules)->error();
        if (null !== $error) {
            $details = (new ErrorFormatter())->formatFlat($error);
            throw new InvalidConfiguration(
                "$file /" . implode('/', $error->data()->fullPath()) . ': ' . implode(' ', $details)
            );
        }
        self::checkInputs($file, $data, 'fragment' === $section);

        return $data;
    }

    /** Reuse the root file's list definitions for includes and single-entry fragments. */
    private static function restrict(\stdClass $rules, string $section, \stdClass $data): void
    {
        $fragment = 'fragment' === $section;
        $extension = $fragment && isset($data->service);
        if ($fragment) {
            $section = match (true) {
                $extension => Fragments::inferredSection($data),
                isset($data->connections) => 'connections',
                default => 'tools',
            };
        }
        if (isset($rules->properties->$section)) {
            $list = $rules->properties->$section;
        } else {
            $list = $rules->{'$defs'}->$section->properties->tools;
            $section = 'tools';
        }
        if ($fragment) {
            $list->minItems = $list->maxItems = 1;
        }
        $rules->properties = (object) [$section => $list];
        $rules->required = [$section];
        if ($extension) {
            $rules->properties->service = $rules->{'$defs'}->id;
            $rules->required[] = 'service';
        }
    }

    /** Check declared tools once per revision. Fragments must be portable without extra includes. */
    private static function checkInputs(string $file, \stdClass $data, bool $fragment): void
    {
        if ($fragment) {
            $entry = $data->connections[0] ?? $data->tools[0];
            foreach ([$entry, ...($entry->tools ?? [])] as $item) {
                if (isset($item->file)) {
                    throw new InvalidConfiguration("$file: fragment includes are not allowed.");
                }
            }
        }
        $contract = null;
        foreach ([$data, ...($data->connections ?? [])] as $node) {
            foreach ($node->tools ?? [] as $tool) {
                if (!isset($tool->inputSchema)) {
                    continue;
                }
                $contract ??= new InputContract();
                try {
                    $contract->validate((array) $tool->inputSchema);
                } catch (ToolFailure) {
                    throw new InvalidConfiguration("$file: invalid inputSchema for $tool->name.");
                }
            }
        }
    }
}
