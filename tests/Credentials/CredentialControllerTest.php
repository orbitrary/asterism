<?php

declare(strict_types=1);

namespace App\Tests\Credentials;

use App\Access\Principal;
use App\Access\Sessions;
use App\Catalog\Connection;
use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\YamlFiles;
use App\Credentials\PersonalTokens;
use App\Storage\Vault;
use App\Tests\Fixtures\BrowserPage;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exercise the browser boundary with a synthetic local key and a cached browser login.
 *
 * @phpstan-type Submission array<string, string|list<string>>
 */
final class CredentialControllerTest extends WebTestCase
{
    private const ORIGIN = 'https://gateway.example.org';
    private const URL = self::ORIGIN . '/credentials';

    private string $path;
    private KernelBrowser $client;
    private GatewayConfig $config;
    private Connection $service;
    private Principal $local;
    private PersonalTokens $tokens;
    /** @var array{service: string, key: string, token: string, code: string, csrf?: string|null} */
    private array $fields;

    protected function setUp(): void
    {
        $this->path = TemporaryDirectory::path();
        (new Filesystem())->mkdir($this->path);
        $key = bin2hex(random_bytes(24));
        $_SERVER['TEST_CREDENTIAL_HASH'] = hash('sha256', $key);
        $_SERVER['TEST_PROVIDER_SECRET'] = 'synthetic';
        file_put_contents($this->path . '/gateway.yaml', <<<'YAML'
            settings:
              public_url: https://gateway.example.org
              oauth:
                provider:
                  type: oidc
                  issuer: https://id.example.org
                  client_id: example
                  client_secret: '%env(TEST_PROVIDER_SECRET)%'
            users:
              - {id: user, username: User, token_hash: '%env(TEST_CREDENTIAL_HASH)%'}
            connections:
              - id: api
                name: API
                prefix: api
                server: https://api.example.org
                type: http
                policy: permit
                auth: {type: bearer, providers: [{type: personal}]}
                tools: [{name: fetch, description: Fetch, method: GET, path: /fetch}]
            YAML);
        $this->client = self::createClient([], ['REMOTE_ADDR' => '192.0.2.' . random_int(1, 254)]);
        $this->client->disableReboot();
        $vault = new Vault($this->path . '/data', base64_encode(random_bytes(32)));
        $loader = new ConfigLoader(new YamlFiles($this->path, new ArrayAdapter()), 'gateway.yaml', $vault);
        self::getContainer()->set(Vault::class, $vault);
        self::getContainer()->set(ConfigLoader::class, $loader);
        $this->config = $loader->load();
        $this->service = $this->config->connections['api'];
        $this->local = $this->config->principal('user');
        $this->tokens = self::getContainer()->get(PersonalTokens::class);
        $this->fields = [
            'service' => 'api',
            'key' => $key,
            'token' => 'private-token',
            'code' => $this->tokens->start($this->local, $this->service)
        ];
    }

    protected function tearDown(): void
    {
        unset($_SERVER['TEST_CREDENTIAL_HASH'], $_SERVER['TEST_PROVIDER_SECRET']);
        (new Filesystem())->remove($this->path);
        parent::tearDown();
    }

    /** The local API key is accepted only with the correct browser token, owner and service. */
    public function testFormAndSave(): void
    {
        self::assertFalse($this->user('credentials')['services'][0]['stored']);
        $grant = $this->user('credential_start');
        self::assertSame(self::URL, $grant['url']);
        self::assertSame(300, $grant['expires_in']);
        $this->fields['code'] = $grant['code'];
        $this->open();
        BrowserPage::assertLayout($this->client);
        $this->post();
        self::assertResponseIsSuccessful();
        BrowserPage::assertLayout($this->client);
        self::assertTrue($this->user('credentials')['services'][0]['stored']);
        self::assertSame('private-token', $this->tokens->get($this->local, $this->service));
        $this->open();
        $this->post();
        self::assertResponseStatusCodeSame(400);
        BrowserPage::assertLayout($this->client);
        self::assertTrue($this->user('credential_delete')['deleted']);
        self::assertFalse($this->user('credentials')['services'][0]['stored']);
    }

    /**
     * Use the public user tool without putting any upstream token into a tool argument or result.
     *
     * @return array{
     *     url?: string, code?: string, expires_in?: int, services?: list<array{stored: bool, ...}>, deleted?: bool, ...
     * }
     */
    private function user(string $action): array
    {
        $args = 'credentials' === $action ? [] : ['service' => 'api'];
        $this->client->jsonRequest(
            'POST',
            self::ORIGIN . '/api/user',
            ['action' => $action] + $args,
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->fields['key']]
        );
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($this->fields['token'], (string) $this->client->getResponse());

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** A bad explicit key never selects the cookie owner. Native no-referrer forms can send a null origin. */
    public function testBrowserOwner(): void
    {
        $owner = new Principal('user', 'Owner', [], 'https://id.example.org');
        $id = self::getContainer()->get(Sessions::class)->open($owner, $this->config);
        $this->client->getCookieJar()->set(
            new Cookie(Sessions::COOKIE, $id, null, '/', 'gateway.example.org', true, true)
        );
        $this->fields['code'] = $this->tokens->start($owner, $this->service);
        $this->open();
        $this->post(['key' => 'incorrect']);
        self::assertResponseStatusCodeSame(401);
        $this->post(['key' => ''], ['HTTP_ORIGIN' => 'null', 'HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        self::assertSame('private-token', $this->tokens->get($owner, $this->service));
        self::assertNull($this->tokens->get($this->local, $this->service));
    }

    /** Enforce deployment and current access settings even after issuing a code. */
    #[TestWith(['hidden', 404])]
    #[TestWith(['deny', 404])]
    #[TestWith(['hold', 200])]
    public function testAccessChange(string $policy, int $status): void
    {
        foreach (
            [
                'http://gateway.example.org/credentials',
                'https://other.example.org/credentials',
                self::URL . '?key=test'
            ] as $url
        ) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404);
        }
        $this->open();
        $path = $this->path . '/gateway.yaml';
        file_put_contents($path, str_replace('policy: permit', 'policy: ' . $policy, file_get_contents($path)));
        $this->post();
        self::assertResponseStatusCodeSame($status);
        if ('hold' === $policy) {
            self::assertTrue($this->user('credential_delete')['deleted']);
        }
        self::assertNull($this->tokens->get($this->local, $this->service));
    }

    /** @return iterable<string, array{Submission, array<string, string>, int}> */
    public static function invalidForms(): iterable
    {
        yield 'origin' => [[], ['HTTP_ORIGIN' => 'https://other.example.org'], 403];
        yield 'null origin' => [[], ['HTTP_ORIGIN' => 'null'], 403];
        yield 'cross-site' => [[], ['HTTP_SEC_FETCH_SITE' => 'cross-site'], 403];
        yield 'csrf' => [['csrf' => str_repeat('a', 64)], [], 403];
        yield 'array' => [['token' => ['x']], [], 400];
        yield 'format' => [[], ['CONTENT_TYPE' => 'application/json'], 415];
        yield 'body' => [[], ['CONTENT_LENGTH' => '65537'], 413];
        yield 'no owner' => [['key' => ''], [], 401];
        yield 'wrong code' => [['code' => 'not-valid'], [], 400];
        yield 'invalid credential' => [['token' => "bad\rheader"], [], 400];
    }

    /**
     * Reject malformed submissions without storing any credential.
     *
     * @param Submission $fields
     * @param array<string, string> $headers
     */
    #[DataProvider('invalidForms')]
    public function testInvalidForm(array $fields, array $headers, int $status): void
    {
        $this->open();
        $this->post($fields, $headers);
        self::assertResponseStatusCodeSame($status);
        self::assertNull($this->tokens->get($this->local, $this->service));
    }

    /** Obtain a fresh challenge as a browser would. */
    private function open(): void
    {
        $page = $this->client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $cookie = $this->client->getResponse()->headers->getCookies()[0];
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('strict', $cookie->getSameSite());
        $this->fields['csrf'] = $page->filterXPath('//input[@name="csrf"]')->attr('value');
    }

    /**
     * No private field can appear in the response body or headers.
     *
     * @param Submission $fields
     * @param array<string, string> $headers
     */
    private function post(array $fields = [], array $headers = []): void
    {
        $this->client->request('POST', self::URL, $fields + $this->fields, [], $headers + [
            'HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ]);
        $response = $this->client->getResponse();
        self::assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        foreach (['code', 'key', 'token'] as $name) {
            self::assertStringNotContainsString($this->fields[$name], (string) $response);
        }
    }
}
