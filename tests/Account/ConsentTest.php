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
        $this->form('/oauth/consent', [
            'decision' => 'allow', 'csrf' => $consent->filterXPath('//input[@name="csrf"]')->attr('value'),
        ], 303);
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::CALLBACK . '?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $params);
        self::assertSame('client-state', $params['state']);
        $tokens = $this->form('/oauth/token', $grant + [
            'code' => $params['code'], 'code_verifier' => self::VERIFIER,
            'redirect_uri' => self::CALLBACK, 'grant_type' => 'authorization_code',
        ], 200);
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
