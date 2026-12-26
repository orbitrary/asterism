<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Access\Decision;
use App\Access\Principal;
use App\Account\Accounts;
use App\Catalog\Connection;

/** A validated snapshot for a single request or console invocation. */
final readonly class GatewayConfig
{
    public const DEFAULT_DISCOVERY_TIMEOUT = 10;

    /**
     * @param array<string, Principal> $accounts Keyed by the SHA-256 digest of a random API key.
     * @param array<string, Connection> $connections
     * @param list<string> $help
     * @param list<string> $knownGroups Names explicitly configured in this profile.
     */
    public function __construct(
        private array $accounts,
        public array $connections,
        public Decision $default,
        public array $help,
        public SecuritySettings $security = new SecuritySettings(),
        public ?AssistantSettings $assistant = null,
        public UpdateSettings $updates = new UpdateSettings(),
        public int $discoveryTimeout = self::DEFAULT_DISCOVERY_TIMEOUT,
        public ?ConfigTool $authoring = null,
        public ConfirmationSettings $confirmation = new ConfirmationSettings(),
        private ?Accounts $users = null,
        public array $knownGroups = [],
    ) {
    }

    /** Select a local identity for an operator's discovery command. */
    public function principal(string $id): Principal
    {
        foreach ($this->accounts as $account) {
            if ($account->id === $id) {
                return $account;
            }
        }

        $user = $this->users?->find('id', $id);
        if ($user?->active()) {
            return $user->principal();
        }

        throw new InvalidConfiguration('Unknown user ID.');
    }

    /** Resolve a presented high-entropy key without keeping the clear text. */
    public function authenticate(#[\SensitiveParameter] string $header): ?Principal
    {
        if (!preg_match('/\ABearer ([a-zA-Z0-9._~+\/=-]{32,512})\z/i', $header, $match)) {
            return null;
        }

        return $this->users?->bearer($header)?->principal() ?? $this->accounts[hash('sha256', $match[1])] ?? null;
    }
}
