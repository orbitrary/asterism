<?php

declare(strict_types=1);

namespace App\Credentials;

use App\Configuration\Environment;
use App\Configuration\InvalidConfiguration;
use App\Storage\Vault;

/** A stored service credential is usable only with its original connection, destination and header. */
final readonly class ServiceSecrets
{
    private const STORE = 'upstream-service';

    public function __construct(private Vault $vault)
    {
    }

    /** Exports carry the reference, so an operator can provide an environment override on another host. */
    public static function reference(string $id): string
    {
        $key = strtoupper(substr(hash('sha256', $id), 0, 20));

        return "%env(ASTERISM_UPSTREAM_$key)%";
    }

    /** Environment values, including an explicit empty value, always take precedence. */
    public static function locked(string $reference): bool
    {
        $name = substr($reference, 5, -2);

        return isset($_ENV[$name]) || isset($_SERVER[$name]) || false !== getenv($name);
    }

    /** The caller validates the whole connection and commits this value in the same transaction. */
    public function replace(\stdClass $node, #[\SensitiveParameter] string $value): void
    {
        $reference = self::reference($node->id);
        $node->auth ??= (object) ['type' => 'bearer'];
        if (
            !isset($node->server, $node->auth->type) || '' === $value || strlen($value) > 16384
            || $reference !== ($node->auth->credentials ?? $reference) || self::locked($reference)
        ) {
            throw new \DomainException('locked_setting');
        }
        $node->auth->credentials = $reference;
        $this->vault->put(self::STORE, $node->id, ['target' => self::target($node), 'value' => $value]);
    }

    /** A reference copied into a different connection never resolves to the original database secret. */
    public function resolve(\stdClass $node): string
    {
        $reference = $node->auth->credentials;
        if ($reference !== self::reference($node->id) || self::locked($reference)) {
            return Environment::secret($reference);
        }
        $stored = $this->vault->get(self::STORE, $node->id);
        if (($stored['target'] ?? null) !== self::target($node)) {
            throw new InvalidConfiguration("Missing credential for the current destination of $node->id.");
        }

        return $stored['value'];
    }

    /** Removing an authentication plan also removes the fallback secret, including during bulk imports. */
    public function discardUnused(?\stdClass $previous, \stdClass $next): void
    {
        $active = array_column($next->connections, null, 'id');
        foreach ($previous->connections ?? [] as $node) {
            $reference = self::reference($node->id);
            if (
                ($node->auth->credentials ?? null) === $reference
                && ($active[$node->id]->auth->credentials ?? null) !== $reference
            ) {
                $this->vault->delete(self::STORE, $node->id);
            }
        }
    }

    /** @return list<string|null> */
    private static function target(\stdClass $node): array
    {
        return [$node->server, $node->auth->type, $node->auth->header ?? null];
    }
}
