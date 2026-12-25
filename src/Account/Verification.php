<?php

declare(strict_types=1);

namespace App\Account;

use App\Access\Principal;
use App\Storage\Database;

/** Issue short-lived, single-use mailbox proofs. No unverified external identity can mutate an account. */
final readonly class Verification
{
    public function __construct(private Database $db, private Accounts $accounts, private ConfirmationMail $mail)
    {
    }

    /** Bind updates to the existing revision. A failed delivery leaves no usable token. */
    public function request(string $purpose, string $email, ?Account $user, ?string $external = null): void
    {
        if (!$this->mail->enabled()) {
            throw new \DomainException('verification_required');
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $this->db->run('DELETE FROM asterism_proofs WHERE expires <= ?', [time()]);
        $this->db->run(
            'INSERT INTO asterism_proofs (digest,address,purpose,account_id,revision,external_id,expires)'
            . ' VALUES (?,?,?,?,?,?,?)',
            [$hash, $email, $purpose, $user?->id, $user?->revision, $external, time() + 1800],
        );
        try {
            $this->mail->send($purpose, $email, $token);
        } catch (\Throwable) {
            $this->db->run('DELETE FROM asterism_proofs WHERE digest=?', [$hash]);
            throw new \DomainException('mail_failed');
        }
    }

    /** A mail link never logs a user in. An explicit POST completes just the requested operation. */
    public function confirm(#[\SensitiveParameter] string $token): void
    {
        $this->db->transaction(function () use ($token) {
            $hash = hash('sha256', $token);
            $row = $this->db->run('SELECT * FROM asterism_proofs WHERE digest=? AND expires>?', [
                $hash, time(),
            ])->fetch();
            if (!$row) {
                throw new \DomainException('invalid_proof');
            }
            $this->db->run('DELETE FROM asterism_proofs WHERE digest=?', [$hash]);
            $revision = 'register' === $row['purpose'] ? null : $row['revision'];
            $user = $row['account_id'] ? $this->accounts->require($row['account_id'], $revision) : null;
            if ('external' === $row['purpose']) {
                $this->link($row['external_id'], $row['address'], $user);
            } elseif ($user && 'register' === $row['purpose'] && !$user->verified && $user->email === $row['address']) {
                $this->db->run('UPDATE asterism_accounts SET verified=1 WHERE id=?', [$user->id]);
            } elseif ($user && 'change' === $row['purpose'] && !$this->accounts->find('email', $row['address'])) {
                $this->accounts->identify($user, $row['address'], true);
            } else {
                throw new \DomainException('invalid_proof');
            }
        });
    }

    /** Reuse a previous verification only for the same provider subject and unchanged address. */
    public function external(#[\SensitiveParameter] Principal $identity): ?Account
    {
        if (null === $this->db->get('founder')) {
            throw new \DomainException('login_failed');
        }
        $email = Accounts::email($identity->email ?? '');
        $external = $identity->key();
        $linked = $this->accounts->find('external_id', $external);
        if ($linked?->verified && $linked->email === $email) {
            return $linked;
        }
        $current = $linked ?? $this->accounts->find('email', $email);
        if (!$identity->verified) {
            $this->request('external', $email, $current, $external);

            return null;
        }

        return $this->db->transaction(fn () => $this->link($external, $email, $current));
    }

    /** Never merge two different linked subjects, even if a directory recycles a mailbox. */
    private function link(string $external, string $email, ?Account $account): Account
    {
        $match = $this->accounts->find('email', $email);
        $linked = $this->accounts->find('external_id', $external);
        if (
            ($match && $match->id !== $account?->id) || ($linked && $linked->id !== $account?->id)
            || null === $this->db->get('founder')
        ) {
            throw new \DomainException('linked_account');
        }

        return $account
            ? $this->accounts->identify($account, $email, true, $external)
            : $this->accounts->create($email, null, true, $external);
    }
}
