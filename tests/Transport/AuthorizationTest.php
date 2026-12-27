<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Identity\ProviderHttp;
use App\Storage\Vault;
use App\Tests\Fixtures\BrowserPage;
use App\Tests\Fixtures\OpenIdProvider;
use App\Tests\Fixtures\TemporaryDirectory;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Follow a public MCP client's browser redirect chain through a signed test identity and real grants. */
final class AuthorizationTest extends WebTestCase
{
    private const BASE = 'https://public.example.org';
    private const REDIRECT = 'https://client.example.org/return';
    private const VERIFIER = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private KernelBrowser $client;
    private OpenIdProvider $provider;
    private MockClock $clock;
    private MockHttpClient $upstream;
    private string $directory;
    /** @var array{client_id: string, resource: string} */
    private array $grant;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $files = new Filesystem();
        $files->copy(__DIR__ . '/../../docs/examples/oidc.yaml', $this->directory . '/gateway.yaml');
        $files->copy(__DIR__ . '/../../docs/examples/weather.yaml', $this->directory . '/asterism/weather.yaml');
        $_SERVER['ASTERISM_IDP_SECRET'] = 'client-test-only';
        $this->client = self::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2))]);
        $this->client->disableReboot();
        $this->clock = new MockClock();
        $vault = new Vault($this->directory . '/data', base64_encode(random_bytes(32)), $this->clock);
        $yaml = new YamlFiles($this->directory, new ArrayAdapter());
        $loader = new ConfigLoader($yaml, 'gateway.yaml', $vault, defaultUri: self::BASE);
        self::getContainer()->set('clock', $this->clock);
        self::getContainer()->set(Vault::class, $vault);
        self::getContainer()->set(ConfigLoader::class, $loader);
        $this->provider = new OpenIdProvider();
        self::getContainer()->set(ProviderHttp::class, $this->provider->http);
        $this->upstream = new MockHttpClient(new JsonMockResponse(['temperature' => 20]));
        self::getContainer()->set('asterism.upstream_client', $this->upstream);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['ASTERISM_IDP_SECRET']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** DEFAULT_URI replaces the example's public_url for both metadata and origin checks. */
    public function testDeploymentOrigin(): void
    {
        $path = '/.well-known/oauth-authorization-server';
        $this->client->request('GET', 'https://gateway.example.org' . $path);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', self::BASE . $path);
        self::assertResponseIsSuccessful();
        $metadata = json_decode($this->response()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(self::BASE, $metadata['issuer']);
        self::assertSame(self::BASE . '/oauth/authorize', $metadata['authorization_endpoint']);
    }

    /**
     * Browser consent precedes IdP login. Only the exact registered redirect receives a gateway code.
     *
     * @return array{access_token: string, refresh_token: string, ...}
     */
    private function login(bool $dedicated = true): array
    {
        $this->client->jsonRequest('POST', self::BASE . '/mcp', []);
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString(
            '/.well-known/oauth-protected-resource/mcp',
            $this->response()->headers->get('WWW-Authenticate'),
        );
        $csrf = $this->consent();
        $this->post('/oauth/consent', ['decision' => 'allow', 'csrf' => $csrf], 303);
        $login = $this->redirect('https://id.example.org/authorize');
        self::assertSame('S256', $login['code_challenge_method']);
        self::assertSame(self::BASE . '/oauth/callback', $login['redirect_uri']);
        self::assertNotSame('client-state', $login['state']);
        $this->provider->authorize($login['nonce'], $dedicated);
        $callback = self::BASE . '/oauth/callback?' . http_build_query([
            'state' => $login['state'],
            'code' => 'idp-code',
        ]);
        $this->client->request('GET', $callback);
        self::assertResponseStatusCodeSame(303);
        $params = $this->redirect(self::REDIRECT);
        self::assertSame('client-state', $params['state']);
        self::assertSame(self::BASE, $params['iss']);
        $this->client->request('GET', $callback);
        self::assertResponseStatusCodeSame(400);

        return $this->post('/oauth/token', $this->grant + [
            'code' => $params['code'], 'code_verifier' => self::VERIFIER,
            'redirect_uri' => self::REDIRECT, 'grant_type' => 'authorization_code',
        ]);
    }

    /** An authenticated client can prompt the owner for a missing token without learning its value. */
    public function testPersonalCredential(): void
    {
        $pair = $this->login(false);
        $this->provider->unsupportedExchange();
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer ' . $pair['access_token']];
        $this->client->jsonRequest('POST', self::BASE . '/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => [
                'name' => 'call',
                'arguments' => ['tool' => 'wt_forecast', 'arguments' => ['city' => 'Berlin']],
            ],
        ], $headers);
        $failure = json_decode($this->response()->getContent(), true)['result'];
        self::assertTrue($failure['isError']);
        self::assertSame('credentials_required', $failure['structuredContent']['error']);
        self::assertStringContainsString('credential_start', $failure['content'][0]['text']);
        $this->client->jsonRequest(
            'POST',
            self::BASE . '/api/user',
            ['action' => 'credential_start', 'service' => 'weather'],
            $headers,
        );
        $grant = json_decode($this->response()->getContent(), true);
        self::assertSame(self::BASE . '/credentials', $grant['url']);
        $this->client->request('GET', $grant['url']);
        self::assertSame(1, preg_match('/name="csrf" value="([a-f0-9]+)"/', $this->response()->getContent(), $fields));
        $this->client->request('POST', $grant['url'], [
            'csrf' => $fields[1], 'service' => 'weather', 'code' => $grant['code'], 'token' => 'owner-secret',
        ], server: ['HTTP_ORIGIN' => self::BASE, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('owner-secret', $this->response()->getContent());
        $this->provider->unsupportedExchange();
        $this->upstream->setResponseFactory($http = new JsonMockResponse(['temperature' => 20]));
        $this->call($pair, 200);
        self::assertContains('Authorization: Bearer owner-secret', $http->getRequestOptions()['headers']);
        self::assertSame(1, $this->upstream->getRequestsCount());
    }

    /** Tokens authorize both views. Fresh permissions replace cached groups even before access expiry. */
    public function testFullFlow(): void
    {
        $pair = $this->login();
        $this->client->jsonRequest('POST', self::BASE . '/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'status', 'arguments' => (object) []],
        ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $pair['access_token']]);
        self::assertResponseIsSuccessful();
        $status = json_decode($this->response()->getContent(), true)['result']['structuredContent'];
        self::assertSame('alex', $status['username']);
        self::assertSame(['developers'], $status['groups']);
        self::assertStringNotContainsString('secret', $this->response()->getContent());
        $http = new JsonMockResponse(['temperature' => 20]);
        $this->upstream->setResponseFactory($http);
        $this->call($pair, 200);
        self::assertContains('Authorization: Bearer weather-secret', $http->getRequestOptions()['headers']);
        $this->upstream->setResponseFactory(new JsonMockResponse(['error' => 'weather-secret'], ['http_code' => 403]));
        $this->call($pair, 502);
        self::assertStringNotContainsString('secret', $this->response()->getContent());
        self::assertSame(2, $this->upstream->getRequestsCount());
        self::assertCount(0, $this->provider->responses);
        $next = $this->post('/oauth/token', $this->grant + [
            'grant_type' => 'refresh_token',
            'refresh_token' => $pair['refresh_token'],
        ]);
        self::assertNotSame($pair['refresh_token'], $next['refresh_token']);
        $this->call($pair, 401);
        $this->provider->revokeGroup();
        $this->clock->sleep(61);
        $this->call($next, 404);
        self::assertSame(2, $this->upstream->getRequestsCount());
        $this->post('/oauth/revoke', ['client_id' => $this->grant['client_id'], 'token' => $next['refresh_token']]);
        $this->call($next, 401);
    }

    /** Discard an unreadable cached copy and require a current profile for the same login. */
    #[TestWith(['truncated', true])]
    #[TestWith([false, true])]
    #[TestWith(['truncated', false])]
    public function testUnreadableProfileCache(string|bool $value, bool $renew): void
    {
        $cache = new class extends ArrayAdapter {
            /** Keep this isolated cache across browser requests, as the deployment's filesystem adapter does. */
            public function reset(): void
            {
            }
        };
        self::getContainer()->set('cache.app', $cache);
        $pair = $this->login();
        $keys = array_keys($cache->getValues());
        $name = array_find($keys, static fn ($key) => str_starts_with($key, 'asterism.profile.'));
        self::assertNotNull($name);
        $cache->save($cache->getItem($name)->set($value));
        if ($renew) {
            $this->provider->revokeGroup();
        } else {
            $this->provider->responses->append(new Response(503));
        }

        $this->call($pair, $renew ? 404 : 401);
        self::assertCount(0, $this->provider->responses);
        $this->provider->revokeGroup();
        $this->call($pair, $renew ? 404 : 401);
        self::assertCount(2, $this->provider->responses);
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    /** A rejected consent or mismatched CSRF value cannot redirect to the provider. */
    public function testDenyAndCsrf(): void
    {
        $csrf = $this->consent();
        $this->post('/oauth/consent', ['decision' => 'allow', 'csrf' => str_repeat('0', 64)], 400);
        BrowserPage::assertLayout($this->client);
        $this->post('/oauth/consent', ['decision' => 'deny', 'csrf' => $csrf], 303);
        $params = $this->redirect(self::REDIRECT);
        self::assertSame('access_denied', $params['error']);
        self::assertSame('client-state', $params['state']);
        $this->post('/oauth/consent', ['decision' => 'allow', 'csrf' => $csrf], 400);
        self::assertCount(1, $this->provider->responses);
    }

    /** Register a new public client and inspect the escaped consent page before third-party requests. */
    private function consent(): string
    {
        $this->client->jsonRequest('POST', self::BASE . '/oauth/register', [
            'client_name' => 'Tools & Tasks',
            'redirect_uris' => [self::REDIRECT],
            'token_endpoint_auth_method' => 'none',
        ]);
        self::assertResponseStatusCodeSame(201);
        $this->grant = [
            'client_id' => json_decode($this->response()->getContent(), true)['client_id'],
            'resource' => self::BASE . '/mcp',
        ];
        $query = $this->grant + [
            'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'state' => 'client-state', 'scope' => 'mcp',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        $this->client->request('GET', self::BASE . '/oauth/authorize?' . http_build_query($query));
        self::assertResponseIsSuccessful();
        BrowserPage::assertLayout($this->client);
        self::assertCount(1, $this->provider->responses);
        self::assertStringContainsString('Tools &amp; Tasks', $this->response()->getContent());
        self::assertSame(1, preg_match('/name="csrf" value="([a-f0-9]+)"/', $this->response()->getContent(), $matches));

        return $matches[1];
    }

    /**
     * Send an authenticated operation without setting a default Authorization header for the browser.
     *
     * @param array{access_token: string, ...} $pair
     */
    private function call(array $pair, int $status): void
    {
        $this->client->jsonRequest('POST', self::BASE . '/api/tools/wt_forecast', ['city' => 'Berlin'], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $pair['access_token'],
        ]);
        self::assertResponseStatusCodeSame($status);
    }

    /**
     * Submit the raw form so duplicate detection and origin checks run as on the wire.
     *
     * @param array<string, string> $fields
     * @return ($path is '/oauth/token' ? array{access_token: string, refresh_token: string, ...} : array{})
     */
    private function post(string $path, array $fields, int $status = 200): array
    {
        $this->client->request('POST', self::BASE . $path, server: [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_ORIGIN' => self::BASE,
        ], content: http_build_query($fields));
        self::assertResponseStatusCodeSame($status);

        return json_decode($this->response()->getContent(), true) ?? [];
    }

    /**
     * Check the full redirect target independently of the generated parameters.
     *
     * @return array<string, string>
     */
    private function redirect(string $target): array
    {
        [$uri, $query] = explode('?', $this->response()->headers->get('Location'), 2);
        self::assertSame($target, $uri);
        parse_str($query, $fields);

        return $fields;
    }

    /** Read the most recent response without bypassing the kernel. */
    private function response(): \Symfony\Component\HttpFoundation\Response
    {
        return $this->client->getResponse();
    }
}
