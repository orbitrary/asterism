<?php

declare(strict_types=1);

namespace App\Account;

use App\Configuration\Settings;
use App\Storage\Database;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Bootstrap and recovery are restricted to the installation's original administrator. */
final readonly class Passwords
{
    public function __construct(
        private Database $db,
        private Settings $settings,
        private Accounts $accounts,
        private Verification $verification,
        private ConfirmationMail $mail,
        #[Autowire('%kernel.secret%')] #[\SensitiveParameter] private string $secret,
    ) {
    }

    /** @return array{Account,bool} The second value restricts this session to replacing the password. */
    public function login(string $address, #[\SensitiveParameter] string $password): array
    {
        $email = Accounts::email($address);
        if ('' !== $this->secret && hash_equals($this->secret, $password)) {
            return [$this->accounts->bootstrap($email), true];
        }
        $user = $this->accounts->find('email', $email);
        $valid = $user?->matches($password) ?? sodium_crypto_pwhash_str_verify(Accounts::DUMMY, $password);
        if (!$valid || !$user) {
            throw new \DomainException('login_failed');
        }
        if (!$user->active()) {
            $resend = $user->mustVerify && !$user->verified && $this->mail->enabled();
            throw new \DomainException($resend ? 'verification_pending' : 'pending');
        }

        return [$user, false];
    }

    /** Password hashing stays outside the database lock. Never allow the recovery credential as a password. */
    public function hash(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $repeat): string
    {
        if (
            strlen($password) < 12 || strlen($password) > 1024 || '' === trim($password)
            || $password !== $repeat || hash_equals($this->secret, $password) || str_contains($password, "\0")
        ) {
            throw new \DomainException('password_invalid');
        }

        return sodium_crypto_pwhash_str(
            $password,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
        );
    }

    /** Public registration never grants a role. A failed delivery can be retried from the login page. */
    public function register(
        string $address,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $repeat,
    ): void {
        if (!$this->registration()) {
            throw new \DomainException('access_denied');
        }
        $email = Accounts::email($address);
        $hash = $this->hash($password, $repeat);
        $verify = $this->mail->enabled();
        $account = $this->db->transaction(function () use ($email, $hash, $verify) {
            return $this->accounts->find('email', $email) ? null : $this->accounts->create($email, $hash, $verify);
        });
        if ($account && $verify) {
            $this->verification->request('register', $email, $account);
        }
    }

    /** Recovery must be set up before someone can reserve the administrator's intended address. */
    public function registration(): bool
    {
        return '1' === $this->settings->values()['ASTERISM_REGISTRATION'] && null !== $this->db->get('founder');
    }

    /** Changing a local address requires the existing password even when there is no mail transport. */
    public function email(Account $user, string $address, #[\SensitiveParameter] string $password): ?Account
    {
        if (null !== $user->external || !$user->matches($password)) {
            throw new \DomainException('access_denied');
        }
        $email = Accounts::email($address);
        if ($this->accounts->find('email', $email)) {
            throw new \DomainException('address_taken');
        }
        if (!$this->mail->enabled()) {
            if ($user->mustVerify) {
                throw new \DomainException('verification_required');
            }

            return $this->accounts->identify($user, $email, false);
        }
        $this->verification->request('change', $email, $user);

        return null;
    }
}
