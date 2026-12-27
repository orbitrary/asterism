<?php

declare(strict_types=1);

namespace App\Tests\OAuth;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\OAuth\Registration;
use App\OAuth\Server;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/** Exercise discovery, public registration and input rejection without any identity provider requests. */
final class OAuthControllerTest extends WebTestCase
{
    private const ORIGIN = 'https://gateway.example.org';
    private const CALLBACK = 'https://client.example.org/oauth/return?source=chat';
    private const CLIENT = [
        'client_name' => 'Desktop client',
        'token_endpoint_auth_method' => 'none',
        'redirect_uris' => [self::CALLBACK],
    ];

    private KernelBrowser $client;
    private Vault $vault;
    private MockClock $clock;
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        (new Filesystem())->mkdir($this->directory);
        $_SERVER['TEST_DCR_SECRET'] = 'example-client-secret';
        file_put_contents($this->directory . '/gateway.yaml', <<<'YAML'
            settings:
              public_url: https://gateway.example.org
              oauth:
                redirect_hosts: [client.example.org, 127.0.0.1]
                provider:
                  type: oidc
                  issuer: https://issuer.example.org
                  client_id: gateway
                  client_secret: '%env(TEST_DCR_SECRET)%'
            YAML);
        $this->client = self::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2))]);
        $this->client->disableReboot();
        $this->clock = new MockClock();
        $this->vault = new Vault($this->directory . '/data', base64_encode(random_bytes(32)), $this->clock);
        $files = new YamlFiles($this->directory, new ArrayAdapter());
        self::getContainer()->set(Vault::class, $this->vault);
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, 'gateway.yaml', $this->vault));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['TEST_DCR_SECRET']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** Metadata is identical at both resource locations and tied to the configured HTTPS host. */
    public function testMetadata(): void
    {
        $path = '/.well-known/oauth-protected-resource';
        $this->client->request('GET', self::ORIGIN . $path);
        $resource = $this->body(200);
        self::assertSame('Asterism', $resource['resource_name']);
        self::assertSame(self::ORIGIN . '/mcp', $resource['resource']);
        self::assertSame([self::ORIGIN], $resource['authorization_servers']);
        $this->client->request('GET', self::ORIGIN . $path . '/mcp');
        self::assertSame($resource, $this->body(200));
        $this->client->request('GET', self::ORIGIN . '/.well-known/oauth-authorization-server');
        $server = $this->body(200);
        self::assertSame(self::ORIGIN, $server['issuer']);
        self::assertSame(self::ORIGIN . '/oauth/authorize', $server['authorization_endpoint']);
        self::assertSame(self::ORIGIN . '/oauth/register', $server['registration_endpoint']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);
        self::assertSame(['none'], $server['token_endpoint_auth_methods_supported']);
        foreach (['https://elsewhere.example.org', 'http://gateway.example.org'] as $origin) {
            $this->client->request('GET', $origin . $path);
            $this->body(404);
        }
        file_put_contents($this->directory . '/gateway.yaml', 'settings: {policy: deny}');
        $this->client->request('GET', self::ORIGIN . $path);
        $this->body(404);
    }

    /** Register without a client secret. Only a successful exchange extends the thirty-day lifetime. */
    public function testPublicRegistration(): void
    {
        $uris = [self::CALLBACK, 'http://127.0.0.1:8000/callback'];
        $this->client->jsonRequest('POST', self::ORIGIN . '/oauth/register', ['redirect_uris' => $uris] + self::CLIENT);
        $client = $this->body(201);
        $id = $client['client_id'];
        self::assertArrayNotHasKey('client_secret', $client);
        self::assertSame($uris, $client['redirect_uris']);
        self::assertSame('none', $client['token_endpoint_auth_method']);
        self::assertSame('mcp', $client['scope']);
        self::assertSame(self::ORIGIN . '/mcp', $this->vault->get('clients', $id)['resource']);
        $this->clock->sleep(20 * 86400);
        (new Registration($this->vault, $this->clock))->renew($id);
        $this->clock->sleep(20 * 86400);
        self::assertNotNull($this->vault->get('clients', $id));
        $this->clock->sleep(11 * 86400);
        self::assertNull($this->vault->get('clients', $id));
    }

    /** Credentials, non-allowlisted hosts, alternate schemes and reserved query keys cannot be registered. */
    public function testUnsafeCallbacks(): void
    {
        foreach (
            [
                'http://client.example.org/return', 'http://localhost:9000/', 'https://client.example.org.other.org/',
                'https://user:pass@client.example.org/', 'https://client.example.org/#x', self::CALLBACK . '&%63ode=x',
                self::CALLBACK . '&iss=x',
                self::CALLBACK . '&state=x',
                self::CALLBACK . '&error=x',
                self::CALLBACK . '&x=%0A',
                'https://client.example.org/\x', null, ['invalid'],
            ] as $uri
        ) {
            $this->client->jsonRequest(
                'POST',
                self::ORIGIN . '/oauth/register',
                ['redirect_uris' => [$uri]] + self::CLIENT,
            );
            self::assertSame(['error' => 'invalid_redirect_uri'], $this->body(400));
        }
    }

    /** Reject incompatible grants, hostile names, malformed registrations and oversized bodies. */
    public function testClientMetadata(): void
    {
        foreach (
            [
                ['token_endpoint_auth_method' => 'client_secret_basic'], ['grant_types' => ['password']],
                ['client_name' => '<input>'], ['client_name' => "Client\nName"], ['response_types' => ['token']],
                ['scope' => 'admin'], ['client_secret' => 'not-accepted'], ['scope' => null],
            ] as $change
        ) {
            $this->client->jsonRequest('POST', self::ORIGIN . '/oauth/register', $change + self::CLIENT);
            self::assertSame(['error' => 'invalid_client_metadata'], $this->body(400));
        }
        $this->client->jsonRequest(
            'POST',
            self::ORIGIN . '/oauth/register',
            ['client_name' => str_repeat('x', 32769)] + self::CLIENT
        );
        self::assertSame(['error' => 'invalid_request'], $this->body(400));
    }

    /** Unknown revocations are silent. Duplicate parameters and HTTP client authentication fail. */
    public function testClientForms(): void
    {
        $headers = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
        $url = self::ORIGIN . '/oauth/revoke';
        $form = 'client_id=test&token=unknown';
        $this->client->request('POST', $url, server: $headers, content: $form);
        self::assertResponseIsSuccessful();
        self::assertSame('', $this->client->getResponse()->getContent());
        $this->client->request('POST', $url, server: $headers, content: $form . '&%74oken=second');
        self::assertSame(['error' => 'invalid_request'], $this->body(400));
        $headers['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('user:secret');
        $this->client->request(
            'POST',
            self::ORIGIN . '/oauth/token',
            server: $headers,
            content: 'grant_type=refresh_token',
        );
        self::assertSame(['error' => 'invalid_client'], $this->body(400));
    }

    /** Consent could have succeeded just before the login expired. Do not return an orphaned pair. */
    public function testSessionMissingAtExchange(): void
    {
        $this->client->jsonRequest('POST', self::ORIGIN . '/oauth/register', self::CLIENT);
        $client = [
            'client_id' => $this->body(201)['client_id'],
            'resource' => self::ORIGIN . '/mcp',
            'redirect_uri' => self::CALLBACK,
        ];
        $query = $client + [
            'response_type' => 'code', 'state' => 'state', 'code_challenge_method' => 'S256',
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
        ];
        $location = (new Server($this->vault))->complete($query, $client['resource'], 'expired-session', true);
        parse_str(parse_url($location, PHP_URL_QUERY), $params);
        $body = http_build_query($client + [
            'grant_type' => 'authorization_code', 'code' => $params['code'],
            'code_verifier' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk',
        ]);
        $headers = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
        $this->client->request('POST', self::ORIGIN . '/oauth/token', server: $headers, content: $body);
        self::assertSame(['error' => 'invalid_grant'], $this->body(400));
    }

    /**
     * Return the JSON body after verifying response privacy.
     *
     * @return array<string, string|int|bool|list<string>>
     */
    private function body(int $status): array
    {
        self::assertResponseStatusCodeSame($status);
        $response = $this->client->getResponse();
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertStringNotContainsString('example-client-secret', $response->getContent());

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
