<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Identity\LdapLogin;
use App\Storage\Vault;
use App\Tests\Fixtures\BrowserPage;
use App\Tests\Fixtures\TemporaryDirectory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Ldap\Adapter\CollectionInterface;
use Symfony\Component\Ldap\Adapter\QueryInterface;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Exception\InvalidCredentialsException;
use Symfony\Component\Ldap\LdapInterface;

/** Drive a public OAuth client from registration to an LDAP-backed gateway request. */
final class LdapGrantTest extends WebTestCase
{
    private const ORIGIN = 'https://gateway.example.org';
    private const CALLBACK = 'https://client.example.org/callback';
    private const USER_DN = 'uid=test,ou=people,dc=example,dc=org';
    private const GROUP = 'cn=editors,dc=example,dc=org';

    private KernelBrowser $client;
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path('asterism-ldap-');
        (new Filesystem())->mkdir($this->directory);
        $_SERVER['TEST_LDAP_BIND'] = 'synthetic-reader';
        file_put_contents($this->directory . '/gateway.yaml', <<<'YAML'
            settings:
              public_url: https://gateway.example.org
              oauth:
                redirect_hosts: [client.example.org]
                provider:
                  type: ldap
                  issuer: office
                  host: directory.example.org
                  base_dn: ou=people,dc=example,dc=org
                  bind_dn: uid=reader,dc=example,dc=org
                  bind_password: '%env(TEST_LDAP_BIND)%'
                  credentials: [weatherKey]
            YAML);
        $this->client = self::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2))]);
        $this->client->disableReboot();
        $vault = new Vault($this->directory . '/vault', base64_encode(random_bytes(32)));
        $files = new YamlFiles($this->directory, new ArrayAdapter());
        self::getContainer()->set(Vault::class, $vault);
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, 'gateway.yaml', $vault));
        self::getContainer()->set(LdapLogin::class, $this->directoryLogin());
    }

    protected function tearDown(): void
    {
        unset($_SERVER['TEST_LDAP_BIND']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** Only the LDAP transport is mocked. The gateway issues and verifies its own grant. */
    public function testConsentAndAuthenticatedStatus(): void
    {
        [$client, $csrf] = $this->authorize();
        $this->form('/oauth/consent', [
            'csrf' => $csrf,
            'decision' => 'allow',
            'username' => 'test',
            'password' => 'test+password',
        ]);
        self::assertResponseStatusCodeSame(303);
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::CALLBACK . '?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $params);
        self::assertSame('client-state', $params['state']);
        self::assertSame(self::ORIGIN, $params['iss']);

        $this->form('/oauth/token', $client + [
            'grant_type' => 'authorization_code', 'code' => $params['code'],
            'code_verifier' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk',
        ]);
        self::assertResponseIsSuccessful();
        $token = $this->json()['access_token'];
        $this->client->request('POST', self::ORIGIN . '/api/status', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json',
        ], content: '{}');
        self::assertResponseIsSuccessful();
        $status = $this->json();
        self::assertSame('user-42', $status['id']);
        self::assertSame('test', $status['username']);
        self::assertSame([self::GROUP], $status['groups']);
    }

    /** A failed bind consumes consent and never redirects or reveals the directory error. */
    public function testRejectedPassword(): void
    {
        [, $csrf] = $this->authorize();
        foreach (['wrong', 'test+password'] as $password) {
            $this->form('/oauth/consent', [
                'csrf' => $csrf,
                'decision' => 'allow',
                'username' => 'test',
                'password' => $password,
            ]);
            self::assertResponseStatusCodeSame(400);
            self::assertFalse($this->client->getResponse()->headers->has('Location'));
            self::assertStringNotContainsString('directory diagnostic', $this->client->getResponse()->getContent());
        }
    }

    /**
     * Register a new public client and use the RFC 7636 Appendix B PKCE example.
     *
     * @return array{array{client_id: string, redirect_uri: string, resource: string}, string}
     */
    private function authorize(): array
    {
        $this->client->jsonRequest('POST', self::ORIGIN . '/oauth/register', [
            'client_name' => 'Example', 'token_endpoint_auth_method' => 'none', 'redirect_uris' => [self::CALLBACK],
        ]);
        self::assertResponseStatusCodeSame(201);
        $client = [
            'client_id' => $this->json()['client_id'],
            'redirect_uri' => self::CALLBACK,
            'resource' => self::ORIGIN . '/mcp',
        ];
        $query = $client + [
            'state' => 'client-state', 'response_type' => 'code', 'scope' => 'mcp', 'code_challenge_method' => 'S256',
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
        ];
        $page = $this->client->request('GET', self::ORIGIN . '/oauth/authorize?' . http_build_query($query));
        self::assertResponseIsSuccessful();
        BrowserPage::assertLayout($this->client);
        self::assertCount(1, $page->filterXPath('//input[@name="password" and @type="password"]'));

        return [$client, $page->filterXPath('//input[@name="csrf"]')->attr('value')];
    }

    /**
     * Preserve form encoding and the origin of the browser that received consent.
     *
     * @param array<string, string> $fields
     */
    private function form(string $path, array $fields): void
    {
        $this->client->request('POST', self::ORIGIN . $path, server: [
            'HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], content: http_build_query($fields));
    }

    /**
     * No private directory value belongs in a client response.
     *
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $body = $this->client->getResponse()->getContent();
        foreach (['synthetic-reader', 'test+password', 'synthetic-credential'] as $secret) {
            self::assertStringNotContainsString($secret, $body);
        }

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    /** Model a single local entry and verify that both the reader bind and user bind occur. */
    private function directoryLogin(): LdapLogin
    {
        $entries = $this->createStub(CollectionInterface::class);
        $entries->method('toArray')->willReturn([new Entry(self::USER_DN, [
            'uid' => ['test'],
            'entryUUID' => ['user-42'],
            'memberOf' => [self::GROUP],
            'weatherKey' => ['synthetic-credential'],
        ])]);
        $query = $this->createStub(QueryInterface::class);
        $query->method('execute')->willReturn($entries);
        $ldap = $this->createMock(LdapInterface::class);
        $ldap->method('escape')->willReturn('test');
        $ldap->expects(self::once())->method('query')->willReturn($query);
        $ldap->expects(self::exactly(2))->method('bind')->willReturnCallback(static function ($dn, $password): void {
            $expected = self::USER_DN === $dn ? 'test+password' : 'synthetic-reader';
            if ($expected !== $password) {
                throw new InvalidCredentialsException('directory diagnostic');
            }
        });

        return new LdapLogin(static fn () => $ldap);
    }
}
