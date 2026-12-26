<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Tests\Fixtures\PortalCase;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Browser identity is mandatory both for downstream client consent and for tool execution approval. */
final class ConsentTest extends PortalCase
{
    private const CALLBACK = 'https://client.example.org/return';
    private const VERIFIER = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public function testClientConsentAndRevocation(): void
    {
        $this->signIn();
        $this->post('/logout', [], '/account');
        [$authorize, $grant] = $this->beginAuthorization();
        $this->post('/login', ['email' => self::FOUNDER, 'password' => self::PASSWORD]);
        self::assertResponseRedirects($authorize, 303);
        $consent = $this->client->followRedirect();
        self::assertStringContainsString('Reports & export', $consent->text());
        $previous = $consent->filterXPath('//input[@name="csrf"]')->attr('value');
        $this->post('/logout', [], '/account');
        $this->post('/login', ['email' => self::FOUNDER, 'password' => self::PASSWORD]);
        $this->form('/oauth/consent', ['decision' => 'allow', 'csrf' => $previous], 400);
        $consent = $this->get($authorize);
        self::assertStringContainsString(self::FOUNDER, $consent->text());
        $tokens = $this->approve($grant, $consent->filterXPath('//input[@name="csrf"]')->attr('value'));
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer ' . $tokens['access_token']];
        $this->client->request('GET', self::ORIGIN . '/openapi.json', server: $auth);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Reports & export', $this->get('/account')->text());
        $this->post('/account', ['action' => 'client', 'client' => $grant['client_id']]);
        self::assertResponseRedirects('/account', 303);
        self::assertStringNotContainsString('Reports & export', $this->get('/account')->text());
        $this->client->request('GET', self::ORIGIN . '/openapi.json', server: $auth);
        self::assertResponseStatusCodeSame(401);
        $this->form('/oauth/token', $grant + [
            'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'],
        ], 400);
    }

    /** A signed web login changes both tool lists without another discovery or an upstream user token. */
    public function testSsoGroupsFilterThePublishedCatalogForOAuthAndApiKeys(): void
    {
        $this->signIn();
        $this->publishReports();
        $user = $this->action('users.create', ['email' => 'alex@example.org'])['user'];
        $this->action('users.assign', ['id' => $user['id'], 'role' => 'user', 'groups' => ['staff']]);
        $this->action('settings.update', [
            'ASTERISM_LOGIN' => 'oidc', 'OIDC_CLIENT_ID' => 'asterism',
            'OIDC_ISSUER' => 'https://id.example.org/application/o/asterism/', 'OIDC_CLIENT_SECRET' => 'synthetic-only',
        ]);
        $this->post('/logout', [], '/account');
        $this->assertTools($this->accounts->key($this->accounts->require($user['id'])), 'rp_write');
        [$authorize, $grant] = $this->beginAuthorization();
        $this->get('/login/sso');
        self::assertResponseStatusCodeSame(303);
        $url = $this->client->getResponse()->headers->get('Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->provider->authorize($params['nonce'], email: $user['email']);
        $this->get('/login/callback?' . http_build_query(['state' => $params['state'], 'code' => 'test-only']));
        self::assertResponseRedirects($authorize, 303);
        $consent = $this->client->followRedirect();
        $tokens = $this->approve($grant, $consent->filterXPath('//input[@name="csrf"]')->attr('value'));
        $this->post('/logout', [], '/account');
        $owner = $this->accounts->require($user['id']);
        self::assertSame(['staff'], $owner->groups);
        self::assertSame(['developers'], $owner->externalGroups);
        $this->assertTools($tokens['access_token'], 'rp_read');
        $this->assertTools($this->accounts->key($owner), 'rp_read');
        self::assertSame('credentials_required', $this->call($tokens['access_token'], 403)['error']);
        self::assertSame(1, $this->upstream->getRequestsCount());
    }

    public function testStaticIdentitiesCannotUseLegacyConfirmationPasswords(): void
    {
        $key = str_repeat('a', 48);
        file_put_contents($this->root . '/gateway.yaml', "users:\n  - id: local-alex\n    username: Alex\n"
            . "    token_hash: '%env(ASTERISM_TEST_STATIC_KEY)%'\nconnections: []\n");
        $_ENV['ASTERISM_TEST_STATIC_KEY'] = hash('sha256', $key);
        try {
            $this->service('confirm');
            $reply = $this->call($key, 403);
        } finally {
            unset($_ENV['ASTERISM_TEST_STATIC_KEY']);
        }
        self::assertSame('managed_account_required', $reply['error']);
        self::assertArrayNotHasKey('confirmation', $reply);
    }

    public function testConfirmationRequiresAccountAndCanBeWithdrawn(): void
    {
        $owner = $this->signIn();
        $key = $this->accounts->key($owner);
        $this->service('confirm');
        $this->post('/logout', [], '/account');
        $question = $this->call($key, 403)['confirmation'];
        self::assertStringNotContainsString('asterism:password:issue', $question['message']);
        $this->client->request('GET', $question['url']);
        self::assertResponseRedirects('/login', 303);
        $this->post('/login', ['email' => self::FOUNDER, 'password' => self::PASSWORD]);
        self::assertResponseRedirects(substr($question['url'], strlen(self::ORIGIN)), 303);
        $review = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('rp_read', $review->text());
        $this->client->request('POST', self::ORIGIN . '/confirm', [
            'action' => 'approve', 'csrf' => $review->filterXPath('//input[@name="csrf"]')->first()->attr('value'),
            'id' => $question['id'], 'code' => $question['code'], 'remember' => '1', 'scope' => 'tool',
        ], server: ['HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->upstream->getRequestsCount());
        $this->upstream->setResponseFactory(new JsonMockResponse(['ok' => true]));
        self::assertTrue($this->call($key, 200)['result']['ok']);
        $page = $this->get('/account/access');
        $grant = $page->filterXPath('//form[button[@value="withdraw"]]/input[@name="item"]')->attr('value');
        $this->post('/account/access', ['action' => 'withdraw', 'item' => $grant]);
        self::assertResponseRedirects('/account/access', 303);
        self::assertSame('confirmation_required', $this->call($key, 403)['error']);
        self::assertSame(1, $this->upstream->getRequestsCount());
    }

    /** @return array{string, array<string,string>} */
    private function beginAuthorization(): array
    {
        $this->client->jsonRequest('POST', self::ORIGIN . '/oauth/register', [
            'client_name' => 'Reports & export', 'redirect_uris' => [self::CALLBACK],
            'token_endpoint_auth_method' => 'none',
        ]);
        self::assertResponseStatusCodeSame(201);
        $grant = [
            'client_id' => json_decode($this->client->getResponse()->getContent(), true)['client_id'],
            'resource' => self::ORIGIN . '/mcp',
        ];
        $query = $grant + [
            'redirect_uri' => self::CALLBACK, 'response_type' => 'code', 'state' => 'client-state', 'scope' => 'mcp',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        $authorize = '/oauth/authorize?' . http_build_query($query);
        $this->get($authorize);
        self::assertResponseRedirects('/login', 303);

        return [$authorize, $grant];
    }

    /**
     * @param array<string,string> $grant
     * @return array<string,mixed>
     */
    private function approve(array $grant, string $csrf): array
    {
        $this->form('/oauth/consent', ['decision' => 'allow', 'csrf' => $csrf], 303);
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::CALLBACK . '?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $params);
        self::assertSame('client-state', $params['state']);
        return $this->form('/oauth/token', $grant + [
            'code' => $params['code'], 'code_verifier' => self::VERIFIER,
            'redirect_uri' => self::CALLBACK, 'grant_type' => 'authorization_code',
        ], 200);
    }

    /** The operator can collect both tools before the first user signs in. */
    private function publishReports(): void
    {
        $this->action('connections.save', ['definition' => (object) [
            'id' => 'api', 'prefix' => 'rp', 'name' => 'Reports', 'type' => 'openapi',
            'server' => 'https://api.example.org', 'discovery' => (object) ['scope' => 'personal'],
            'auth' => (object) ['type' => 'bearer', 'providers' => [(object) ['type' => 'personal']]],
            'tools' => [
                (object) ['name' => 'read', 'permit' => ['developers']],
                (object) ['name' => 'write', 'permit' => ['staff'], 'deny' => ['developers']],
            ],
        ]]);
        $response = ['200' => ['description' => 'OK']];
        $this->upstream->setResponseFactory(new JsonMockResponse([
            'openapi' => '3.0.3', 'info' => ['title' => 'Reports', 'version' => '1'],
            'paths' => ['/reports' => [
                'get' => ['operationId' => 'read', 'responses' => $response],
                'post' => ['operationId' => 'write', 'responses' => $response],
            ]],
        ]));
        $this->action('discover', ['connection' => 'api']);
        self::assertSame(1, $this->upstream->getRequestsCount());
    }

    private function assertTools(string $key, string $visible): void
    {
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer ' . $key];
        $args = ['service' => 'api'];
        $this->client->jsonRequest('POST', self::ORIGIN . '/api/list', $args, $headers);
        self::assertResponseIsSuccessful();
        $list = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$visible], array_column($list['items'], 'name'));
        $this->client->jsonRequest('POST', self::ORIGIN . '/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'list', 'arguments' => $args],
        ], $headers);
        self::assertResponseIsSuccessful();
        $reply = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($list, $reply['result']['structuredContent']);
    }

    /** @return array<string,mixed> */
    private function call(string $key, int $status): array
    {
        $this->client->request('POST', self::ORIGIN . '/api/tools/rp_read', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $key, 'CONTENT_TYPE' => 'application/json',
        ], content: '{}');
        self::assertResponseStatusCodeSame($status);

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string,string> $fields
     * @return array<string,mixed>
     */
    private function form(string $path, array $fields, int $status): array
    {
        $this->client->request('POST', self::ORIGIN . $path, server: [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_ORIGIN' => self::ORIGIN,
        ], content: http_build_query($fields));
        self::assertResponseStatusCodeSame($status);

        return json_decode($this->client->getResponse()->getContent(), true) ?? [];
    }
}
