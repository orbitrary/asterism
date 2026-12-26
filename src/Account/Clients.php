<?php

declare(strict_types=1);

namespace App\Account;

use App\Storage\Vault;

/** A revocable index of downstream logins, partitioned by account and client registration. */
final readonly class Clients
{
    public function __construct(private Vault $vault)
    {
    }

    /** Associate each new grant with its own login, including repeated consent for a client. */
    public function authorize(Account $user, string $client, #[\SensitiveParameter] string $session): void
    {
        $this->vault->locked($user->id, function () use ($user, $client, $session) {
            $index = $this->live($user);
            $index[$client][] = $session;
            $this->vault->put('account-clients', $user->id, $index, time() + 28800);
        });
    }

    /** @return array<string,string> Client names are untrusted presentation text. */
    public function names(Account $user): array
    {
        $clients = [];
        foreach ($this->live($user) as $client => $_) {
            $clients[$client] = $this->vault->get('clients', $client)['client_name'] ?? $client;
        }

        return $clients;
    }

    /** Removing the login invalidates both tokens and any unexchanged code for this account only. */
    public function revoke(Account $user, string $client): void
    {
        $this->vault->locked($user->id, function () use ($user, $client) {
            $index = $this->live($user);
            foreach ($index[$client] ?? [] as $session) {
                $this->vault->delete('login', $session);
            }
            unset($index[$client]);
            $this->vault->put('account-clients', $user->id, $index, time() + 28800);
        });
    }

    /** @return array<string,list<string>> Drop grants that expired, were revoked or lost their account revision. */
    private function live(Account $user): array
    {
        $index = [];
        foreach ($this->vault->get('account-clients', $user->id) ?? [] as $client => $sessions) {
            foreach ($sessions as $session) {
                $record = $this->vault->get('login', $session);
                if (($record['account'] ?? null) === $user->id && $user->revision === $record['revision']) {
                    $index[$client][] = $session;
                }
            }
        }

        return $index;
    }
}
