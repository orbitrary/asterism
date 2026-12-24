<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Gateway\ToolFailure;
use Opis\JsonSchema\CompliantValidator;

/** A request-local binding between a restricted caller contract and a complete upstream input. */
final readonly class ArgumentBinding
{
    private const MAX_BYTES = 262_144;
    private \stdClass $upstream;
    /** @var array<string, mixed> Only this contract is published to callers. */
    public array $schema;

    /**
     * Normalize both SDK arrays and imported objects without changing the cached listing.
     *
     * @param array<string, mixed> $schema
     * @param list<string> $expose
     */
    public function __construct(array $schema, public \stdClass $fixed, public array $expose)
    {
        if (self::size($fixed) > self::MAX_BYTES) {
            throw new ToolFailure('invalid_argument_binding', 503);
        }
        $this->upstream = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $this->schema = (array) (new ArgumentProjection())->project($this->upstream, $fixed, $expose);
    }

    /** Recheck the complete input before resolving execution credentials or sending a request. */
    public function apply(\stdClass $arguments): \stdClass
    {
        $complete = $this->merge($arguments, $this->fixed);
        if (self::size($complete) > self::MAX_BYTES) {
            throw new ToolFailure('request_too_large', 413);
        }
        if (!(new CompliantValidator())->validate($complete, $this->upstream)->isValid()) {
            throw new ToolFailure('invalid_arguments');
        }

        return $complete;
    }

    /** Combine disjoint fields. A caller may never provide a fixed leaf, even with the same value. */
    private function merge(\stdClass $input, \stdClass $fixed): \stdClass
    {
        $result = clone $input;
        foreach (get_object_vars($fixed) as $key => $value) {
            $name = (string) $key;
            if (!property_exists($input, $name)) {
                $result->$name = $value;
            } elseif ($value instanceof \stdClass && $input->$name instanceof \stdClass) {
                $result->$name = $this->merge($input->$name, $value);
            } else {
                throw new ToolFailure('invalid_arguments');
            }
        }

        return $result;
    }

    /** Bound the encoded request including values added by the operator. */
    private static function size(\stdClass $value): int
    {
        $json = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES, 64);

        return false === $json ? PHP_INT_MAX : strlen($json);
    }
}
