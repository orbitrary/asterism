<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Identity\LdapLogin;
use App\Tests\Fixtures\PortalCase;
use Symfony\Component\Ldap\Adapter\CollectionInterface;
use Symfony\Component\Ldap\Adapter\QueryInterface;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\LdapInterface;

/** Verify the managed sign-in callbacks with a signed synthetic IdP and a simulated LDAPS directory. */
final class IdentityTest extends PortalCase
{
    private const EMAIL = 'alex@example.org';

    public function testOidcUsesTheVerifiedEmailOfAnExistingAccount(): void
    {
        $this->signIn();
        $new = $this->action('users.create', ['email' => self::EMAIL])['user'];
        $this->action('users.assign', ['id' => $new['id'], 'role' => 'user']);
        $this->action('settings.update', [
            'ASTERISM_LOGIN' => 'oidc', 'OIDC_CLIENT_ID' => 'asterism',
            'OIDC_ISSUER' => 'https://id.example.org/application/o/asterism/', 'OIDC_CLIENT_SECRET' => 'synthetic-only',
        ]);
        $this->post('/logout', [], '/account');
        $this->get('/login/sso');
        self::assertResponseStatusCodeSame(303);
        $url = $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://id.example.org/authorize?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        self::assertSame(self::ORIGIN . '/login/callback', $params['redirect_uri']);
        self::assertContains('email', explode(' ', $params['scope']));
        self::assertSame('S256', $params['code_challenge_method']);
        $this->provider->authorize($params['nonce'], email: strtoupper(self::EMAIL));
        $callback = '/login/callback?' . http_build_query(['state' => $params['state'], 'code' => 'test-only']);
        $this->get($callback);
        self::assertResponseRedirects('/account', 303);
        $page = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::EMAIL, $page->text());
        self::assertCount(0, $page->filterXPath('//input[@name="email"]'));
        self::assertTrue($this->accounts->require($new['id'])->verified);
        $this->get('/admin');
        self::assertResponseStatusCodeSame(403);
        $this->post('/logout', [], '/account');
        $this->get($callback);
        self::assertResponseStatusCodeSame(401);
    }

    public function testLdapCanOnlyCreateAnInactiveAccount(): void
    {
        $entries = $this->createStub(CollectionInterface::class);
        $entries->method('toArray')->willReturn([new Entry('uid=alex,dc=example,dc=org', [
            'uid' => ['alex'], 'entryUUID' => ['id-42'], 'mail' => [self::EMAIL], 'isVerified' => ['TRUE'],
        ])]);
        $query = $this->createStub(QueryInterface::class);
        $query->method('execute')->willReturn($entries);
        $ldap = $this->createMock(LdapInterface::class);
        $ldap->method('escape')->willReturn('alex');
        $ldap->expects(self::exactly(2))->method('query')->willReturn($query);
        $ldap->expects(self::exactly(4))->method('bind');
        self::getContainer()->set(LdapLogin::class, new LdapLogin(static fn () => $ldap));
        $this->signIn();
        $this->action('settings.update', [
            'ASTERISM_LOGIN' => 'ldap', 'LDAP_HOST' => 'directory.example.org',
            'LDAP_BASE_DN' => 'dc=example,dc=org', 'LDAP_BIND_DN' => 'uid=reader,dc=example,dc=org',
            'LDAP_BIND_PASSWORD' => 'synthetic-reader', 'LDAP_VERIFIED' => 'isVerified',
        ]);
        $this->post('/logout', [], '/account');
        $form = ['action' => 'ldap', 'username' => 'alex', 'password' => 'test-only'];
        $this->post('/login', $form);
        self::assertResponseStatusCodeSame(403);
        $user = $this->accounts->find('email', self::EMAIL);
        self::assertTrue($user->verified);
        self::assertFalse($user->active());
        $this->action('users.assign', ['id' => $user->id, 'role' => 'user']);
        $this->post('/login', $form);
        self::assertResponseRedirects('/account', 303);
        self::assertStringContainsString(self::EMAIL, $this->client->followRedirect()->text());
        self::assertCount(2, $this->accounts->users());
    }
}
