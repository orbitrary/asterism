<?php

declare(strict_types=1);

namespace App\Account;

use App\Access\Principal;
use App\Storage\Database;

/** The sole writer for account identity, activation and credential changes. */
final readonly class Accounts
{
    public const DUMMY = '$argon2id$v=19$m=65536,t=2,p=1$QaV79bgFpG0aCnGTzytJwQ'
        . '$Zs+KhLBi6ON/7W0E1r6n7rbHyptdFj2YUpTaMRaPBEg';

    public function __construct(private Database $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function users(): array
    {
        $rows = $this->db->run('SELECT * FROM asterism_accounts ORDER BY created DESC, email');
        $groups = $this->db->run("SELECT slot, payload FROM asterism_state WHERE slot LIKE 'sso-groups.%'")
            ->fetchAll(\PDO::FETCH_KEY_PAIR);

        return array_map(static function ($row) use ($groups) {
            $row['external_groups'] = $groups['sso-groups.' . $row['id']] ?? null;

            return Account::fromRow($row)->summary();
        }, $rows->fetchAll());
    }

    /** Validate and canonicalize once before any identity match. */
    public static function email(string $address): string
    {
        $email = strtolower(trim($address));
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('invalid_email');
        }

        return $email;
    }

    /** Restrict the dynamic identifier to indexed application fields. */
    public function find(string $field, #[\SensitiveParameter] string $value): ?Account
    {
        if (!in_array($field, ['email', 'id', 'external_id', 'owner_key', 'api_hash'], true)) {
            throw new \LogicException('Unknown field.');
        }
        $row = $this->db->run("SELECT * FROM asterism_accounts WHERE $field = ?", [$value])->fetch();

        if (!$row) {
            return null;
        }
        $row['blocked'] = $this->db->get('blocked.' . $row['id']);
        if (null !== $row['external_id']) {
            $row['external_groups'] = $this->db->get('sso-groups.' . $row['id']);
        }

        return Account::fromRow($row);
    }

    /** Require the current account, including when a previous snapshot has been invalidated. */
    public function require(string $id, ?string $revision = null): Account
    {
        $account = $this->find('id', $id);
        if (!$account || (null !== $revision && $revision !== $account->revision)) {
            throw new \DomainException('account_changed');
        }

        return $account;
    }

    /** Only the first successful secret login creates an administrator. All ordinary inserts are inactive. */
    public function bootstrap(string $email): Account
    {
        return $this->db->transaction(function () use ($email) {
            if ($id = $this->db->get('founder')) {
                $user = $this->require($id);
                if ('admin' !== $user->role || $email !== $user->email) {
                    throw new \DomainException('login_failed');
                }

                return $user;
            }
            $account = $this->create($email, null, false);
            $this->db->put('founder', $account->id);
            $this->db->run("UPDATE asterism_accounts SET user_role='admin' WHERE id=?", [$account->id]);

            return $this->require($account->id);
        });
    }

    /** Only store password verifiers. A verified identity may originate at an IdP or a mail challenge. */
    public function create(
        string $address,
        #[\SensitiveParameter] ?string $hash,
        bool $mustVerify,
        ?string $external = null,
    ): Account {
        $email = self::email($address);
        if ($this->find('email', $email)) {
            throw new \DomainException('address_taken');
        }
        $id = bin2hex(random_bytes(16));
        $owner = (new Principal($id, $email, [], 'account'))->key();
        $this->db->run(
            'INSERT INTO asterism_accounts (id,email,owner_key,user_role,password_hash,verified,must_verify,'
            . 'revision,membership,external_id,created) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$id, $email, $owner, 'inactive', $hash, (int) (null !== $external), (int) $mustVerify,
                bin2hex(random_bytes(16)), '[]', $external, time()],
        );

        return $this->require($id);
    }

    /** @param array<array-key,mixed> $groups Validate untrusted input before persisting memberships. */
    public function assign(string $id, string $role, array $groups): void
    {
        if (
            !in_array($role, ['inactive', 'user', 'admin'], true) || !array_is_list($groups)
            || count($groups) > 128 || ('admin' !== $role && $id === $this->db->get('founder'))
        ) {
            throw new \DomainException('invalid_role');
        }
        foreach ($groups as $group) {
            if (!is_string($group) || !preg_match('/\A[^\p{Cc}]{1,128}\z/u', $group) || trim($group) === '') {
                throw new \DomainException('invalid_group');
            }
        }
        $user = $this->require($id);
        $groups = array_values(array_unique($groups));
        if ($role === $user->role && $groups === $user->groups) {
            return;
        }
        $revoke = $role !== $user->role ? ',api_hash=NULL,api_admin=0' : '';
        $this->db->run("UPDATE asterism_accounts SET user_role=?, membership=?, revision=?$revoke WHERE id=?", [
            $role, json_encode($groups, JSON_THROW_ON_ERROR), bin2hex(random_bytes(16)), $id,
        ]);
    }

    /**
     * Replace only provider memberships. Never let a synchronized name define a group for the next login.
     *
     * @param list<string> $known Group names declared by the installed profile and active access rules.
     */
    public function synchronize(Account $user, #[\SensitiveParameter] Principal $identity, array $known): Account
    {
        return $this->db->transaction(function () use ($user, $identity, $known) {
            $current = $this->require($user->id, $user->revision);
            if (
                !$current->active() || !$current->verified || $current->external !== $identity->key()
                || $current->email !== self::email($identity->email ?? '')
            ) {
                throw new \DomainException('account_changed');
            }
            $groups = $this->matchGroups($identity->groups, $known);
            if ($groups === $current->externalGroups) {
                return $current;
            }
            $payload = $groups ? json_encode($groups, JSON_THROW_ON_ERROR) : null;
            $this->db->put('sso-groups.' . $current->id, $payload);
            $result = $this->db->run('UPDATE asterism_accounts SET revision=? WHERE id=? AND revision=?', [
                bin2hex(random_bytes(16)), $current->id, $current->revision,
            ]);
            if (1 !== $result->rowCount()) {
                throw new \DomainException('account_changed');
            }

            return $this->require($current->id);
        });
    }

    /**
     * Match exact names from access rules and manual assignments. Ignore the order of provider claims.
     *
     * @param list<string> $claims
     * @param list<string> $known
     * @return list<string>
     */
    private function matchGroups(#[\SensitiveParameter] array $claims, array $known): array
    {
        $allowed = array_fill_keys($known, true);
        if (array_diff($claims, $known)) {
            $rows = $this->db->run('SELECT membership FROM asterism_accounts WHERE membership <> ?', ['[]']);
            foreach ($rows as $row) {
                foreach (json_decode($row['membership'], true, flags: JSON_THROW_ON_ERROR) as $group) {
                    $allowed[$group] = true;
                }
            }
        }
        $groups = array_values(array_intersect_key(array_combine($claims, $claims), $allowed));
        sort($groups, SORT_STRING);

        return $groups;
    }

    /** An account change invalidates all existing sessions, API keys and approval decisions. */
    public function password(Account $account, #[\SensitiveParameter] string $hash): Account
    {
        return $this->change($account, 'password_hash=?', [$hash]);
    }

    /** Discard any password planted before another person demonstrated mailbox ownership. */
    public function identify(Account $user, string $email, bool $verified, ?string $external = null): Account
    {
        if (null !== $user->external && $user->external !== $external) {
            throw new \DomainException('linked_account');
        }
        $founder = $user->id === $this->db->get('founder');
        if ($external && $founder && !$user->hasPassword()) {
            throw new \DomainException('login_failed');
        }
        $reset = $external && !$founder && !$user->verified ? ',password_hash=NULL' : '';

        return $this->change($user, "email=?,verified=?,external_id=?$reset", [
            self::email($email), (int) $verified, $external,
        ]);
    }

    /** @param list<mixed> $values Reject stale password or email changes. */
    private function change(Account $account, string $update, #[\SensitiveParameter] array $values): Account
    {
        $result = $this->db->run(
            "UPDATE asterism_accounts SET $update,revision=?,api_hash=NULL,api_admin=0 WHERE id=? AND revision=?",
            [...$values, bin2hex(random_bytes(16)), $account->id, $account->revision],
        );
        if (1 !== $result->rowCount()) {
            throw new \DomainException('account_changed');
        }

        return $this->require($account->id);
    }

    /** A user can only subtract from their administrator-assigned permissions. */
    public function restrict(Account $account, string $item, bool $restore): void
    {
        $this->db->transaction(function () use ($account, $item, $restore) {
            $blocked = $this->require($account->id, $account->revision)->blocked;
            $items = $restore ? array_diff($blocked, [$item]) : array_unique([...$blocked, $item]);
            $this->db->put('blocked.' . $account->id, json_encode(array_values($items), JSON_THROW_ON_ERROR));
        });
    }

    /** Explicitly opt into administration. Ordinary keys never acquire this capability on promotion. */
    public function key(Account $account, bool $admin = false, bool $revoke = false): ?string
    {
        if (!$account->active() || ($admin && 'admin' !== $account->role)) {
            throw new \DomainException('access_denied');
        }
        $token = $revoke ? null : 'ast_' . bin2hex(random_bytes(32));
        $result = $this->db->run('UPDATE asterism_accounts SET api_hash=?,api_admin=? WHERE id=? AND revision=?', [
            $token ? hash('sha256', $token) : null, (int) $admin, $account->id, $account->revision,
        ]);

        if (!$revoke && 1 !== $result->rowCount()) {
            throw new \DomainException('account_changed');
        }

        return $token;
    }

    /** A role change or deactivation takes effect at the very next bearer request. */
    public function bearer(#[\SensitiveParameter] string $header, bool $admin = false): ?Account
    {
        if (!preg_match('/\ABearer (ast_[0-9a-f]{64})\z/i', $header, $match)) {
            return null;
        }
        $user = $this->find('api_hash', hash('sha256', $match[1]));

        return $user?->active() && (!$admin || ($user->adminKey && 'admin' === $user->role)) ? $user : null;
    }
}
