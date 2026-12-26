<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Account\Account;
use App\Account\BrowserSession;
use App\Configuration\ConfigLoader;
use App\Tests\Fixtures\PortalCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;

/** Recheck the owner's current permissions when a one-use credential challenge reaches the browser. */
final class BrowserCredentialTest extends PortalCase
{
    private const EMAIL = 'alex@example.org';

    /** A policy edit between the challenge and form submission must also apply to SSO group members. */
    #[TestWith(['permit', 200])]
    #[TestWith(['hold', 200])]
    #[TestWith(['deny', 404])]
    #[TestWith(['hidden', 404])]
    public function testSsoGroupPolicyAtSubmission(string $access, int $status): void
    {
        $owner = $this->externalOwner();
        $key = $this->accounts->key($owner);
        $code = $this->challenge($key);
        $this->connection($access);
        $this->submit($code, $status);
        $this->connection();
        self::assertSame(200 === $status, $this->stored($key));
    }

    /** Provider credentials belong only to the same validated browser identity. */
    public function testBrowserKeepsTheVerifiedProfileForTheAccount(): void
    {
        $owner = $this->externalOwner();
        $this->get('/account');
        $request = $this->client->getRequest();
        self::assertInstanceOf(Request::class, $request);
        $config = self::getContainer()->get(ConfigLoader::class)->load();
        $caller = self::getContainer()->get(BrowserSession::class)->principal($request, $config);
        self::assertNotNull($caller);
        self::assertSame($owner->principal()->key(), $caller->key());
        self::assertSame('identity-token', $caller->subjectToken);
        self::assertGreaterThan(time(), $caller->expiresAt);
    }

    /** A revoked SSO proof cannot silently become a local password session. */
    public function testInvalidProviderSessionRejectsAnOutstandingChallenge(): void
    {
        $key = $this->accounts->key($this->externalOwner());
        $code = $this->challenge($key);
        $this->action('settings.update', ['OIDC_CLIENT_ID' => 'replacement']);
        $this->submit($code, 401);
        self::assertFalse($this->stored($key));
        $this->get('/account');
        self::assertResponseRedirects('/login', 303);
    }

    /** Explicit keys take precedence and an invalid key never falls back to the signed-in owner. */
    public function testExplicitKeyAndLocalSessionRemainIndependent(): void
    {
        $owner = $this->signIn();
        $this->connection();
        $key = $this->accounts->key($owner);
        $code = $this->challenge($key);
        $this->submit($code, 401, 'invalid-key');
        self::assertFalse($this->stored($key));
        $this->submit($code, 200);
        self::assertTrue($this->stored($key));
        $code = $this->challenge($key);
        $this->post('/logout', [], '/account');
        $this->submit($code, 401);
        $this->submit($code, 200, $key);
    }

    /** Make the provider group known to the gateway before completing a signed OIDC login. */
    private function externalOwner(): Account
    {
        $this->signIn();
        $this->connection('staff');
        $new = $this->action('users.create', ['email' => self::EMAIL])['user'];
        $this->action('users.assign', ['id' => $new['id'], 'role' => 'user', 'groups' => ['staff']]);
        $this->action('settings.update', [
            'ASTERISM_LOGIN' => 'oidc', 'OIDC_CLIENT_ID' => 'asterism',
            'OIDC_ISSUER' => 'https://id.example.org/application/o/asterism/', 'OIDC_CLIENT_SECRET' => 'synthetic-only',
        ]);
        $this->post('/logout', [], '/account');
        $this->get('/login/sso');
        self::assertResponseStatusCodeSame(303);
        $url = $this->client->getResponse()->headers->get('Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->provider->authorize($params['nonce'], email: self::EMAIL);
        $this->get('/login/callback?' . http_build_query(['state' => $params['state'], 'code' => 'test-only']));
        self::assertResponseRedirects('/account', 303);

        return $this->accounts->require($new['id']);
    }

    /** Keep the destination unchanged when an operator restricts the connection. */
    private function connection(?string $access = null): void
    {
        $rule = match ($access) {
            'staff' => ['permit' => ['staff', 'developers']],
            'permit', 'hold' => ['permit' => ['developers'], 'access' => $access],
            'deny' => ['deny' => ['developers'], 'access' => 'permit'],
            'hidden' => ['access' => 'hidden'],
            default => ['access' => 'permit'],
        };
        $this->action('connections.save', ['definition' => (object) ($rule + [
            'id' => 'api', 'prefix' => 'rp', 'name' => 'Reports', 'type' => 'http',
            'server' => 'https://api.example.org',
            'auth' => (object) ['type' => 'bearer', 'providers' => [(object) ['type' => 'personal']]],
            'tools' => [(object) ['name' => 'read', 'description' => 'Read', 'method' => 'GET', 'path' => '/report']],
        ])]);
    }

    /** Start a real API challenge without exposing the upstream credential in the API request. */
    private function challenge(string $key): string
    {
        $this->client->jsonRequest('POST', self::ORIGIN . '/api/user', [
            'action' => 'credential_start', 'service' => 'api',
        ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $key]);
        self::assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'];
    }

    private function stored(string $key): bool
    {
        $this->client->jsonRequest('POST', self::ORIGIN . '/api/user', [
            'action' => 'credentials',
        ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $key]);
        self::assertResponseIsSuccessful();
        $result = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $result['services'][0]['stored'];
    }

    /** Submit the HTTPS form using its own CSRF cookie, independently of the portal session. */
    private function submit(string $code, int $status, string $key = ''): void
    {
        $page = $this->get('/credentials');
        $this->client->submit($page->filterXPath('//form')->form(), [
            'service' => 'api', 'code' => $code, 'token' => 'synthetic-upstream', 'key' => $key,
        ], ['HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        self::assertResponseStatusCodeSame($status);
        self::assertStringNotContainsString('synthetic-upstream', $this->client->getResponse()->getContent());
        self::assertSame(0, $this->upstream->getRequestsCount());
    }
}
