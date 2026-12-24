<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Gateway\ToolFailure;
use GuzzleHttp\Psr7\Query;

/** Bind validated OpenAPI arguments to the locations declared by the imported operation. */
final readonly class HttpMapping
{
    /**
     * @param list<string> $pathParameters
     * @param list<string> $queryParameters
     * @param array<string, bool> $queryArrays Array parameter names and their form explode flag.
     */
    public function __construct(
        public array $pathParameters,
        public array $queryParameters,
        public bool $hasBody,
        public array $queryArrays = [],
    ) {
    }

    /** Encode each path segment once and keep query values separate from the path. */
    public function target(string $template, \stdClass $arguments): string
    {
        $segments = [];
        foreach ($this->pathParameters as $name) {
            $value = $this->scalar($arguments->$name ?? null);
            if (
                in_array($value, ['', '.', '..'], true)
                || 0 !== preg_match('~[/\\\\?#\p{Cc}]|%[0-9a-f]{2}~iu', $value)
            ) {
                throw new ToolFailure('invalid_arguments');
            }
            $segments['{' . $name . '}'] = rawurlencode($value);
        }

        return strtr($template, $segments) . $this->query($arguments);
    }

    /** Encode array items individually so only the separator in a packed list stays literal. */
    private function query(\stdClass $arguments): string
    {
        $parts = [];
        foreach ($this->queryParameters as $name) {
            if (!property_exists($arguments, $name)) {
                continue;
            }
            $value = $arguments->$name;
            if (!isset($this->queryArrays[$name])) {
                $parts[] = Query::build([$name => $this->scalar($value)]);
                continue;
            }
            if (!is_array($value) || !$value || !array_is_list($value)) {
                throw new ToolFailure('invalid_arguments');
            }
            $items = array_map($this->scalar(...), $value);
            $parts[] = $this->queryArrays[$name]
                ? Query::build([$name => $items])
                : rawurlencode($name) . '=' . implode(',', array_map(rawurlencode(...), $items));
        }

        return $parts ? '?' . implode('&', $parts) : '';
    }

    /** Preserve numeric precision and serialize booleans as true or false. */
    private function scalar(mixed $value): string
    {
        if (!is_scalar($value) || (is_float($value) && !is_finite($value))) {
            throw new ToolFailure('invalid_arguments');
        }

        return is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
    }
}
