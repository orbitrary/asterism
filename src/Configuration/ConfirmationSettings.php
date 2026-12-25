<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Storage\Vault;

/** Lifetimes for pending requests and browser authentication, independent of user-selected decisions. */
final readonly class ConfirmationSettings
{
    public function __construct(
        public int $sessionTtl = 3600,
        public int $requestTtl = 300,
        public bool $enabled = false,
    ) {
    }

    /** Reject unusable policies at load time, including those from selectors and published workflows. */
    public static function fromConfig(\stdClass $root, ?string $origin, ?Vault $vault): self
    {
        $enabled = self::required($root);
        if ($enabled && (!$origin || !$vault?->configured())) {
            throw new InvalidConfiguration('Confirmation requires a public HTTPS origin and a configured vault.');
        }
        $settings = $root->settings->confirmation ?? null;

        return new self((int) ($settings->session_ttl ?? 3600), (int) ($settings->request_ttl ?? 300), $enabled);
    }

    /** Inspect rules only. Arbitrary argument values may also contain keys named policy or state. */
    private static function required(\stdClass $root): bool
    {
        if ('confirm' === ($root->settings->policy ?? null)) {
            return true;
        }
        foreach ([$root, ...$root->connections] as $node) {
            if (in_array('confirm', (array) ($node->discovery->access ?? []), true)) {
                return true;
            }
            foreach ([$node, ...($node->tools ?? [])] as $rule) {
                if (in_array('confirm', [$rule->state ?? null, $rule->policy ?? null, $rule->access ?? null], true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
