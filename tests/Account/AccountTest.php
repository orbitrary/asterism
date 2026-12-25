<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Account\Passwords;
use App\Tests\Fixtures\PortalCase;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;

/** Test login boundaries and the account lifecycle over real Symfony requests. */
final class AccountTest extends PortalCase
{
    public function testBootstrapAndRecovery(): void
    {
        $this->client->request('GET', 'http://gateway.example.org/login');
        self::assertResponseStatusCodeSame(403);
        $this->get('/register');
        self::assertResponseStatusCodeSame(403);
        $this->post('/login', ['email' => self::FOUNDER, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->accounts->users());
        $this->post('/login', ['email' => strtoupper(self::FOUNDER), 'password' => $_SERVER['APP_SECRET']]);
        self::assertResponseRedirects('/account/password', 303);
        foreach (['/admin', '/account', '/account/access', '/register', '/login/sso'] as $path) {
            $this->get($path);
            self::assertResponseRedirects('/account/password', 303);
        }
        $this->post('/account/password', ['password' => 'short', 'repeat' => 'short']);
        self::assertResponseStatusCodeSame(400);
        $this->post('/account/password', ['password' => self::PASSWORD, 'repeat' => self::PASSWORD]);
        self::assertResponseRedirects('/account', 303);
        $this->get('/admin');
        self::assertResponseIsSuccessful();
        $this->post('/logout', [], '/account');
        $this->post('/login', ['email' => 'someone@example.org', 'password' => $_SERVER['APP_SECRET']]);
        self::assertResponseStatusCodeSame(401);
        self::assertCount(1, $this->accounts->users());
        $this->post('/login', ['email' => self::FOUNDER, 'password' => $_SERVER['APP_SECRET']]);
        self::assertResponseRedirects('/account/password', 303);
        $this->post('/account/password', ['password' => self::PASSWORD . '2', 'repeat' => self::PASSWORD . '2']);
        self::assertResponseRedirects('/account', 303);
        $this->post('/logout', [], '/account');
        $this->post('/login', ['email' => self::FOUNDER, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(401);
        $this->post('/login', ['email' => self::FOUNDER, 'password' => self::PASSWORD . '2']);
        self::assertResponseRedirects('/account', 303);
    }

    public function testRoleAndKeyLifecycle(): void
    {
        $owner = $this->signIn();
        $this->post('/account', ['action' => 'generate', 'csrf' => 'not-a-token']);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->accounts->require($owner->id)->hasKey);
        $page = $this->post('/account', ['action' => 'generate']);
        $token = $page->filterXPath('//code')->first()->text();
        self::assertMatchesRegularExpression('/^ast_[a-f0-9]{64}$/', $token);
        self::assertStringNotContainsString($token, $this->get('/account')->text());
        $this->api('users.list', $token, 401);
        $page = $this->post('/account', ['action' => 'generate', 'admin' => '1']);
        $admin = $page->filterXPath('//code')->first()->text();
        self::assertNull($this->accounts->bearer('Bearer ' . $token));
        $result = $this->api('users.list', $admin, 200);
        self::assertSame(self::FOUNDER, $result['users'][0]['email']);
        self::assertStringNotContainsString($admin, serialize($result));
        $this->api('users.assign', $admin, 422, ['id' => $owner->id, 'role' => 'inactive']);
        $this->api('settings.update', $admin, 200, ['ASTERISM_REGISTRATION' => '1']);
        $this->post('/account', ['action' => 'revoke']);
        $this->api('users.list', $admin, 401);
        $this->post('/logout', [], '/account');
        $user = ['email' => 'sam@example.org', 'password' => self::PASSWORD];
        $this->post('/register', $user + ['repeat' => self::PASSWORD]);
        self::assertResponseIsSuccessful();
        self::assertNull($this->mail);
        $sam = $this->accounts->find('email', $user['email']);
        self::assertSame('inactive', $sam->role);
        $this->post('/login', $user);
        self::assertResponseStatusCodeSame(401);
        $this->action('users.assign', ['id' => $sam->id, 'role' => 'user', 'groups' => ['reader']]);
        $this->post('/login', $user);
        self::assertResponseRedirects('/account', 303);
        $this->get('/admin/tools');
        self::assertResponseStatusCodeSame(403);
        $this->post('/account', ['action' => 'generate', 'admin' => '1']);
        self::assertResponseStatusCodeSame(400);
        $this->post('/account', ['action' => 'email', 'email' => 'other@example.org', 'current' => self::PASSWORD]);
        self::assertResponseRedirects('/account', 303);
        self::assertSame('other@example.org', $this->accounts->require($sam->id)->email);
        $this->action('users.assign', ['id' => $sam->id, 'role' => 'inactive']);
        $this->get('/account');
        self::assertResponseRedirects('/login', 303);
    }

    #[WithEnvironmentVariable('ASTERISM_REGISTRATION', '0')]
    #[WithEnvironmentVariable('ASTERISM_ASK_API_KEY', 'private-value')]
    public function testLockedSettingsCannotBeOverridden(): void
    {
        $user = $this->signIn();
        $page = $this->get('/admin/settings');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('private-value', $page->html());
        self::assertCount(1, $page->filterXPath('//select[@name="ASTERISM_REGISTRATION" and @disabled]'));
        $admin = $this->accounts->key($user, true);
        $result = $this->api('settings.update', $admin, 422, [
            'ASTERISM_POLICY' => 'permit', 'ASTERISM_REGISTRATION' => '1',
        ]);
        self::assertSame('locked_setting', $result['error']);
        self::assertSame('deny', $this->action('settings.show')['fields']['ASTERISM_POLICY']['value']);
        self::assertFalse(self::getContainer()->get(Passwords::class)->registration());
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function api(string $action, string $key, int $status, array $body = []): array
    {
        $this->client->request('POST', self::ORIGIN . '/api/admin/' . $action, server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $key,
        ], content: json_encode((object) $body, JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame($status);

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
