<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Access\Principal;
use App\Account\Passwords;
use App\Account\Verification;
use App\Identity\Profile;
use App\Tests\Fixtures\PortalCase;
use PHPUnit\Framework\Attributes\TestWith;

/** A role and a verified address are independent gates, including when a provider returns that address. */
final class VerificationTest extends PortalCase
{
    private const USER = 'sam@example.org';

    private function enableMail(): void
    {
        $this->action('settings.update', [
            'ASTERISM_REGISTRATION' => '1',
            'MAILER_DSN' => 'smtp://sender:synthetic@mail.example.org:587',
            'MAILER_FROM' => 'sender@example.org',
        ]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testVerificationAndApproval(bool $approveFirst): void
    {
        $this->signIn();
        $this->enableMail();
        $this->post('/logout', [], '/account');
        $login = ['email' => self::USER, 'password' => self::PASSWORD];
        $this->post('/register', $login + ['repeat' => self::PASSWORD]);
        self::assertResponseIsSuccessful();
        $proof = $this->proof();
        self::assertSame(self::USER, $this->mail->getTo()[0]->getAddress());
        self::assertSame('sender@example.org', $this->mail->getFrom()[0]->getAddress());
        self::assertStringNotContainsString(self::PASSWORD, $this->mail->toString());
        $user = $this->accounts->find('email', self::USER);
        self::assertFalse($user->active());
        self::assertTrue($user->mustVerify);
        $grant = ['id' => $user->id, 'role' => 'user'];
        if ($approveFirst) {
            $this->action('users.assign', $grant);
        }
        $this->post('/login', $login);
        self::assertResponseStatusCodeSame(401);
        self::assertCount(1, $this->client->getCrawler()->filterXPath('//button[@value="resend"]'));
        $this->get('/verify?token=' . $proof);
        self::assertFalse($this->accounts->require($user->id)->verified);
        $this->post('/verify', ['token' => $proof]);
        self::assertResponseIsSuccessful();
        $this->post('/verify', ['token' => $proof]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame($approveFirst, $this->accounts->require($user->id)->active());
        if (!$approveFirst) {
            $this->post('/login', $login);
            self::assertResponseStatusCodeSame(401);
            self::assertCount(0, $this->client->getCrawler()->filterXPath('//button[@value="resend"]'));
            $this->action('users.assign', $grant);
        }
        $this->post('/login', $login);
        self::assertResponseRedirects('/account', 303);
        $this->post('/account', ['action' => 'email', 'email' => 'new@example.org', 'current' => self::PASSWORD]);
        self::assertResponseIsSuccessful();
        self::assertSame(self::USER, $this->accounts->require($user->id)->email);
        $this->post('/verify', ['token' => $this->proof()]);
        self::assertResponseIsSuccessful();
        self::assertSame('new@example.org', $this->accounts->require($user->id)->email);
        $this->get('/account');
        self::assertResponseRedirects('/login', 303);
    }

    public function testAdministratorCanResendOnlyPendingProofs(): void
    {
        $this->signIn();
        $this->enableMail();
        $user = $this->action('users.create', ['email' => self::USER])['user'];
        $first = $this->proof();
        $form = ['action' => 'users.resend', 'id' => $user['id']];
        $this->post('/admin/users', $form);
        self::assertResponseRedirects('/admin/users', 303);
        $second = $this->proof();
        self::assertNotSame($first, $second);
        $this->post('/verify', ['token' => $second]);
        self::assertResponseIsSuccessful();
        $this->post('/admin/users', $form);
        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->accounts->require($user['id'])->active());
    }

    public function testFailedDeliveryAndExpiredProof(): void
    {
        $this->signIn();
        $this->enableMail();
        $this->failMail = true;
        try {
            $this->action('users.create', ['email' => self::USER, 'password' => self::PASSWORD]);
            self::fail('Delivery failed.');
        } catch (\DomainException $error) {
            self::assertSame('mail_failed', $error->getMessage());
        }
        self::assertSame(0, (int) $this->db->run('SELECT COUNT(*) FROM asterism_proofs')->fetchColumn());
        $this->failMail = false;
        $this->post('/logout', [], '/account');
        $this->post('/login', ['email' => self::USER, 'password' => self::PASSWORD, 'action' => 'resend']);
        self::assertResponseIsSuccessful();
        $proof = $this->proof();
        $this->db->run('UPDATE asterism_proofs SET expires=0');
        $this->post('/verify', ['token' => $proof]);
        self::assertResponseStatusCodeSame(400);
        self::assertFalse($this->accounts->find('email', self::USER)->verified);
    }

    public function testExternalIdentityRequiresProofBeforeEveryAddressChange(): void
    {
        $this->signIn();
        $verification = self::getContainer()->get(Verification::class);
        $identity = new Principal('101', 'sam', [], 'https://id.example.org', email: self::USER);
        try {
            $verification->external($identity);
            self::fail('Accepted an unverified external identity without a mail transport.');
        } catch (\DomainException $error) {
            self::assertSame('verification_required', $error->getMessage());
        }
        self::assertNull($this->accounts->find('email', self::USER));
        $this->enableMail();
        self::assertNull($verification->external($identity));
        self::assertNull($this->accounts->find('email', self::USER));
        $verification->confirm($this->proof());
        $user = $verification->external($identity);
        self::assertSame('inactive', $user->role);
        self::assertTrue($user->verified);
        self::assertSame($identity->key(), $user->external);
        $this->action('users.assign', ['id' => $user->id, 'role' => 'user']);
        $changed = new Principal('101', 'sam', [], $identity->issuer, email: 'changed@example.org');
        self::assertNull($verification->external($changed));
        self::assertSame(self::USER, $this->accounts->require($user->id)->email);
        $verification->confirm($this->proof());
        $linked = $verification->external($changed);
        self::assertSame($user->id, $linked->id);
        self::assertSame('changed@example.org', $linked->email);
        self::assertTrue($linked->active());
        $this->expectExceptionMessage('access_denied');
        self::getContainer()->get(Passwords::class)->email($linked, self::USER, self::PASSWORD);
    }

    public function testVerifiedProviderMatchesByEmailAndRejectsAnUnrelatedSubject(): void
    {
        $this->signIn();
        $pending = $this->action('users.create', ['email' => self::USER, 'password' => self::PASSWORD])['user'];
        $verification = self::getContainer()->get(Verification::class);
        $config = ['type' => 'oidc', 'issuer' => 'https://id.example.org'];
        $profile = ['sub' => 'sam', 'email' => strtoupper(self::USER), 'email_verified' => true];
        $user = $verification->external(Profile::principal($config, $profile));
        self::assertSame($pending['id'], $user->id);
        self::assertTrue($user->verified);
        self::assertFalse($user->hasPassword());
        self::assertFalse($user->active());
        $this->expectExceptionMessage('linked_account');
        $verification->external(Profile::principal($config, ['sub' => 'other'] + $profile));
    }

    public function testExplicitProviderVerificationOnly(): void
    {
        $claims = ['sub' => '1', 'email' => self::USER, 'email_verified' => 'false'];
        $config = ['type' => 'oidc', 'issuer' => 'https://id.example.org'];
        self::assertFalse(Profile::principal($config, $claims)->verified);
        $ldap = ['type' => 'ldap', 'issuer' => 'directory.example.org', 'mail' => 'mail'];
        $fields = ['sub' => '2', 'mail' => self::USER, 'isVerified' => 'TRUE'];
        self::assertFalse(Profile::principal($ldap, $fields)->verified);
        self::assertTrue(Profile::principal($ldap + ['verified' => 'isVerified'], $fields)->verified);
    }
}
