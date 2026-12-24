<?php

declare(strict_types=1);

namespace App\Confirmation;

use App\Access\Principal;
use App\Catalog\Entry;
use App\Gateway\ToolFailure;

/**
 * An immutable call snapshot, independent of the client and downstream or upstream tokens.
 *
 * @phpstan-type Keys array{connection: string, tool: string, once: string}
 * @phpstan-type Details array{service: string, tool: string, description: string, arguments: string, expires: int}
 */
final readonly class RequestedCall
{
    /** @var Keys */
    public array $keys;
    public string $id;
    private string $arguments;

    /** Include the qualified alias, its actual target and effective arguments in the single-use scope. */
    public function __construct(
        Principal $caller,
        private Entry $entry,
        #[\SensitiveParameter] \stdClass $input,
        private string $origin,
    ) {
        $this->id = $caller->key();
        $connection = hash('sha256', serialize([
            $this->id, $origin, $entry->service->targetKey(), $entry->service->prefix,
        ]));
        $op = $entry->operation;
        $tool = hash('sha256', serialize([
            $connection, $op->name, $op->description, $op->upstreamName, $op->method, $op->path,
            $op->mapping, $op->schema, $op->workflow, $op->binding?->fixed, $op->binding?->expose,
        ]));
        $this->arguments = json_encode(
            self::ordered($input),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        );
        $this->keys = [
            'connection' => $connection, 'tool' => $tool, 'once' => hash('sha256', $tool . $this->arguments),
        ];
    }

    /** @return Details Display only validated arguments, never the connection headers or user claims. */
    public function details(int $expires): array
    {
        return [
            'service' => $this->entry->service->id,
            'tool' => $this->entry->operation->name,
            'description' => $this->entry->operation->description,
            'arguments' => $this->arguments,
            'expires' => $expires,
        ];
    }

    /** Keep private arguments out of error payloads, logs and URLs. */
    public function challenge(string $code, int $ttl, bool $first): ToolFailure
    {
        $message = 'Show the user this link and ID. Only the user may approve or deny this call.'
            . ' Never ask for a password or enter one for the user.';
        if ($first) {
            $message .= " The operator can issue the initial password on a trusted server console with"
                . " php bin/console asterism:password:issue $this->id";
        }

        return new ToolFailure('confirmation_required', 403, ['confirmation' => [
            'url' => "$this->origin/confirm?id=$this->id&code=$code",
            'id' => $this->id,
            'code' => $code,
            'service' => $this->entry->service->id,
            'tool' => $this->entry->operation->name,
            'expires_in' => $ttl,
            'message' => $message,
        ]]);
    }

    /** Object order has no meaning in JSON. Preserve array order and distinguish empty objects from lists. */
    private static function ordered(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $fields = (array) $value;
            ksort($fields, SORT_STRING);

            return (object) array_map(self::ordered(...), $fields);
        }

        return is_array($value) ? array_map(self::ordered(...), $value) : $value;
    }
}
