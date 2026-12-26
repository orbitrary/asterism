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
        $this->service();
        $this->action('connections.save', ['definition' => (object) [
            'id' => 'api', 'prefix' => 'rp', 'name' => 'Reports', 'type' => 'http',
            'server' => 'https://api.example.org', 'permit' => ['developers'],
        ]]);
        $new = $this->action('users.create', ['email' => self::EMAIL])['user'];
        $this->action('users.assign', ['id' => $new['id'], 'role' => 'user', 'groups' => ['staff']]);
        $this->action('settings.update', [
            'ASTERISM_LOGIN' => 'oidc', 'OIDC_CLIENT_ID' => 'asterism',
            'OIDC_GROUPS_SCOPE' => 'membership', 'OIDC_GROUPS_CLAIM' => 'roles',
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
        self::assertContains('membership', explode(' ', $params['scope']));
        self::assertSame('S256', $params['code_challenge_method']);
        $this->provider->authorize($params['nonce'], email: strtoupper(self::EMAIL), groupClaim: 'roles');
        $callback = '/login/callback?' . http_build_query(['state' => $params['state'], 'code' => 'test-only']);
        $this->get($callback);
        self::assertResponseRedirects('/account', 303);
        $page = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::EMAIL, $page->text());
        self::assertCount(0, $page->filterXPath('//input[@name="email"]'));
        $owner = $this->accounts->require($new['id']);
        self::assertTrue($owner->verified);
        self::assertSame(['staff', 'developers'], $owner->principal()->groups);
        $key = $this->accounts->key($owner);
        $this->client->jsonRequest('POST', self::ORIGIN . '/api/list', ['service' => 'api'], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $key,
        ]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('rp_read', $this->client->getResponse()->getContent());
        $this->get('/admin');
        self::assertResponseStatusCodeSame(403);
        $this->post('/logout', [], '/account');
        $this->get($callback);
        self::assertResponseStatusCodeSame(401);
    }

    /** An invalid mapping cannot silently drop a deny group or request unrelated scopes. */
    public function testRejectInvalidGroupMappings(): void
    {
        $this->signIn();
        $fields = $this->action('settings.show')['fields'];
        $invalid = ['OIDC_GROUPS_SCOPE' => 'one two', 'OIDC_GROUPS_CLAIM' => '', 'LDAP_GROUPS' => 'bad,uid'];
        foreach ($invalid as $name => $value) {
            try {
                $this->action('settings.update', [$name => $value]);
                self::fail('An invalid group mapping was accepted.');
            } catch (\DomainException $failure) {
                self::assertSame('invalid_setting', $failure->getMessage());
                self::assertSame($fields[$name], $this->action('settings.show')['fields'][$name]);
            }
        }
    }

    public function testLdapCanOnlyCreateAnInactiveAccount(): void
    {
        $entries = $this->createStub(CollectionInterface::class);
        $name = 'cn=editors,dc=example,dc=org';
        $entry = static fn (array $groups) => [new Entry('uid=alex,dc=example,dc=org', [
            'uid' => ['alex'], 'entryUUID' => ['id-42'], 'mail' => [self::EMAIL], 'isVerified' => ['TRUE'],
            'groupMembership' => $groups,
        ])];
        $entries->method('toArray')->willReturn(
            $entry([$name]),
            $entry(['unknown', $name, $name, 'Admin']),
            $entry([$name, 'other']),
            $entry([])
        );
        $query = $this->createStub(QueryInterface::class);
        $query->method('execute')->willReturn($entries);
        $ldap = $this->createMock(LdapInterface::class);
        $ldap->method('escape')->willReturn('alex');
        $ldap->expects(self::exactly(4))->method('query')->willReturn($query);
        $ldap->expects(self::exactly(8))->method('bind');
        self::getContainer()->set(LdapLogin::class, new LdapLogin(static fn () => $ldap));
        $admin = $this->signIn();
        $this->action('settings.update', [
            'ASTERISM_LOGIN' => 'ldap', 'LDAP_HOST' => 'directory.example.org',
            'LDAP_BASE_DN' => 'dc=example,dc=org', 'LDAP_BIND_DN' => 'uid=reader,dc=example,dc=org',
            'LDAP_BIND_PASSWORD' => 'synthetic-reader', 'LDAP_VERIFIED' => 'isVerified',
            'LDAP_GROUPS' => 'groupMembership',
        ]);
        $this->post('/logout', [], '/account');
        $this->action('users.assign', ['id' => $admin->id, 'role' => 'admin', 'groups' => [$name]]);
        $form = ['action' => 'ldap', 'username' => 'alex', 'password' => 'test-only'];
        $this->post('/login', $form);
        self::assertResponseStatusCodeSame(403);
        $user = $this->accounts->find('email', self::EMAIL);
        self::assertTrue($user->verified);
        self::assertFalse($user->active());
        self::assertSame([], $user->principal()->groups);
        $this->action('users.assign', ['id' => $user->id, 'role' => 'user', 'groups' => ['manual']]);
        $this->post('/login', $form);
        self::assertResponseRedirects('/account', 303);
        self::assertStringContainsString(self::EMAIL, $this->client->followRedirect()->text());
        self::assertCount(2, $this->accounts->users());
        $user = $this->accounts->require($user->id);
        self::assertSame(['manual', $name], $user->principal()->groups);
        $member = array_column($this->accounts->users(), null, 'id')[$user->id];
        self::assertSame([$name], $member['externalGroups']);
        self::assertSame(['manual'], $member['groups']);
        self::assertSame('user', $user->role);
        $key = $this->accounts->key($user);
        $this->post('/logout', [], '/account');
        $this->post('/login', $form);
        self::assertResponseRedirects('/account', 303);
        self::assertSame($user->revision, $this->accounts->require($user->id)->revision);
        $this->post('/logout', [], '/account');
        $this->post('/login', $form);
        self::assertResponseRedirects('/account', 303);
        self::assertSame(['manual'], $this->accounts->bearer('Bearer ' . $key)->principal()->groups);
    }
}
