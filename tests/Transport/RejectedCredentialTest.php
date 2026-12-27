<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Gateway\ToolFailure;
use App\Tests\Fixtures\ManualDiscovery;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Check recovery after a real HTTP status, independently of upstream messages and challenges. */
final class RejectedCredentialTest extends WebTestCase
{
    private const ORIGIN = 'https://gateway.example.org';
    private KernelBrowser $client;
    private MockHttpClient $http;
    private string $directory;
    private string $key;
    private int $requests = 0;

    /** Use a personal override before a synthetic service account and isolate the vault per test. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $this->key = bin2hex(random_bytes(24));
        $_SERVER['TEST_RECOVERY_HASH'] = hash('sha256', $this->key);
        $_SERVER['TEST_RECOVERY_LOGIN'] = 'shared:old%40login';
        $profile = <<<'YAML'
            settings: {public_url: 'https://gateway.example.org', policy: permit}
            users:
              - {id: alex, username: Alex, token_hash: '%env(TEST_RECOVERY_HASH)%'}
            connections:
              - id: api
                name: API
                prefix: api
                type: http
                server: https://api.example.org
                auth: LOGIN
                tools: [{name: fetch, description: Fetch, method: GET, path: /fetch}]
              - {id: spec, name: Files, prefix: doc, type: openapi, server: 'https://files.example.org', auth: LOGIN}
              - {id: remote, name: Git, prefix: git, type: mcp, server: 'https://git.example.org/mcp', auth: LOGIN}
              - id: public
                name: Public
                prefix: pb
                type: http
                server: https://public.example.org
                tools: [{name: read, description: Read, method: GET, path: /read}]
            tools:
              - prefix: rot
                name: run
                description: Run the fetch step.
                steps: [{id: fetch, tool: api_fetch}]
            YAML;
        $auth = "{type: basic, credentials: '%env(TEST_RECOVERY_LOGIN)%',"
            . " providers: [{type: personal}, {type: service}]}";
        (new Filesystem())->dumpFile($this->directory . '/gateway.yaml', str_replace('LOGIN', $auth, $profile));
        $this->client = self::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2))]);
        $this->client->disableReboot();
        $vault = new Vault($this->directory . '/vault', base64_encode(random_bytes(32)));
        $container = self::getContainer();
        $container->set(Vault::class, $vault);
        $container->set(ConfigLoader::class, new ConfigLoader(
            new YamlFiles($this->directory, new ArrayAdapter()),
            'gateway.yaml',
            $vault,
        ));
        $container->set('cache.app', new ArrayAdapter());
        $container->set('asterism.upstream_client', $this->http = new MockHttpClient());
    }

    /** Remove test credentials even if the request failed. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_RECOVERY_HASH'], $_SERVER['TEST_RECOVERY_LOGIN']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** A 401 offers a user action but only the owner can start it and supply a literal Basic login. */
    public function testOwnerReplacesRejectedLogin(): void
    {
        $this->http->setResponseFactory([
            $this->refusal(),
            $this->refusal(),
            $ok = new JsonMockResponse(['ok' => true]),
        ]);
        $failure = $this->post('/api/tools/api_fetch', [], 403);
        self::assertFalse($this->client->getResponse()->headers->has('WWW-Authenticate'));
        self::assertSame('credentials_rejected', $failure['error']);
        self::assertSame('user', $failure['tool']);
        self::assertSame('credential_start', $failure['action']);
        self::assertSame('api', $failure['service']);
        self::assertArrayNotHasKey('code', $failure);
        $mcp = $this->post('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => [
                'name' => 'call',
                'arguments' => ['tool' => 'api_fetch', 'arguments' => (object) []],
            ],
        ])['result'];
        self::assertTrue($mcp['isError']);
        self::assertSame($failure, $mcp['structuredContent']);
        self::assertSame($failure, json_decode($mcp['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(2, $this->http->getRequestsCount());

        $grant = $this->post('/api/user', ['service' => $failure['service'], 'action' => $failure['action']]);
        self::assertSame('user:pass', $grant['credential_format']);
        $form = $this->client->request('GET', $grant['url'])->filterXPath('//form');
        self::assertStringContainsString('user:pass', $form->text());
        $login = 'alex@example.org:pass%40:+word';
        $this->client->submit($form->form(), [
            'service' => $grant['service'], 'code' => $grant['code'], 'key' => $this->key, 'token' => $login,
        ], ['HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($login, $this->client->getResponse()->getContent());
        self::assertSame(['result' => ['ok' => true]], $this->post('/api/tools/api_fetch', []));
        self::assertContains('Authorization: Basic ' . base64_encode($login), $ok->getRequestOptions()['headers']);
        self::assertSame(3, $this->http->getRequestsCount());

        $this->http->setResponseFactory($this->refusal());
        self::assertSame($failure, $this->post('/api/tools/api_fetch', [], 403));
        self::assertTrue($this->post('/api/user', ['action' => 'credentials'])['services'][0]['stored']);
        self::assertSame(4, $this->http->getRequestsCount());
    }

    /** A failed discovery never asks the caller to replace a personal credential. */
    #[TestWith(['spec'])]
    #[TestWith(['remote'])]
    public function testDiscovery(string $service): void
    {
        $this->refuseDiscovery();
        try {
            ManualDiscovery::publish(self::getContainer(), $service);
            self::fail('The upstream denied discovery.');
        } catch (ToolFailure $error) {
            self::assertSame('discovery_access_denied', $error->getMessage());
            self::assertTrue($error->accessDenied);
            self::assertNull($error->credentialAction());
        }
        $failure = $this->post('/api/list', ['service' => $service], 503);
        self::assertSame('discovery_required', $failure['error']);
        self::assertSame(1, $this->requests);
    }

    /** Cold listings leave healthy results intact without probing any upstream. */
    public function testPartialResults(): void
    {
        $this->refuseDiscovery();
        $page = $this->post('/api/list', ['search' => 'fetch']);
        self::assertContains('api_fetch', array_column($page['items'], 'name'));
        self::assertSame('discovery_required', $page['unavailable']['remote']);
        self::assertSame('discovery_required', $page['unavailable']['spec']);
        $this->client->request('GET', self::ORIGIN . '/openapi.json', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->key,
        ]);
        self::assertResponseIsSuccessful();
        $doc = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($page['unavailable'], $doc['x-unavailable']);
        self::assertSame(0, $this->requests);
    }

    /** Consecutive numeric service IDs must stay object keys across all three discovery responses. */
    public function testNumericServiceIds(): void
    {
        $path = $this->directory . '/gateway.yaml';
        file_put_contents($path, str_replace(
            ['id: spec,', 'id: remote,', "credentials: '%env(TEST_RECOVERY_LOGIN)%', ", ', {type: service}'],
            ['id: "0",', 'id: "1",', '', ''],
            file_get_contents($path),
        ));
        $this->refuseDiscovery();
        $search = ['search' => 'fetch'];
        $this->post('/api/list', $search);
        $page = json_decode($this->client->getResponse()->getContent(), flags: JSON_THROW_ON_ERROR);
        self::assertObjectNotHasProperty('credential_actions', $page);
        self::assertInstanceOf(\stdClass::class, $page->unavailable);
        self::assertSame('discovery_required', $page->unavailable->{'0'});
        self::assertSame('discovery_required', $page->unavailable->{'1'});

        $this->post('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'list', 'arguments' => $search],
        ]);
        $rpc = json_decode($this->client->getResponse()->getContent(), flags: JSON_THROW_ON_ERROR);
        self::assertEquals($page, $rpc->result->structuredContent);
        self::assertEquals($page, json_decode($rpc->result->content[0]->text, flags: JSON_THROW_ON_ERROR));

        $this->client->request('GET', self::ORIGIN . '/openapi.json', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->key,
        ]);
        self::assertResponseIsSuccessful();
        $doc = json_decode($this->client->getResponse()->getContent(), flags: JSON_THROW_ON_ERROR);
        self::assertObjectNotHasProperty('x-credential-actions', $doc);
        self::assertSame(0, $this->requests);
        self::assertEquals($page->unavailable, $doc->{'x-unavailable'});
    }

    /** The MCP SDK clones the HTTP client, so count actual requests in the shared callback. */
    private function refuseDiscovery(): void
    {
        $this->http->setResponseFactory(function (): MockResponse {
            ++$this->requests;

            return $this->refusal();
        });
    }

    /** Keep progress and the setup action separate from any decision to repeat a workflow. */
    public function testWorkflow(): void
    {
        $this->http->setResponseFactory($this->refusal());
        $failure = $this->post('/api/tools/rot_run', [], 424);
        self::assertFalse($failure['retryable']);
        self::assertSame('credentials_rejected', $failure['cause']);
        self::assertSame('credential_start', $failure['credential_action']['action']);
        self::assertSame('api', $failure['credential_action']['service']);
        self::assertSame(1, $this->http->getRequestsCount());
    }

    /** Neither an anonymous service nor a permission refusal can prompt for credentials. */
    #[TestWith(['pb_read', 401])]
    #[TestWith(['api_fetch', 403])]
    public function testNoSetup(string $tool, int $status): void
    {
        $this->http->setResponseFactory($this->refusal($status));
        self::assertSame(['error' => 'upstream_rejected'], $this->post('/api/tools/' . $tool, [], 502));
        self::assertSame(1, $this->http->getRequestsCount());
    }

    /** Never expose the upstream body or challenge, even when it mentions a different HTTP status. */
    private function refusal(int $status = 401): MockResponse
    {
        return new MockResponse('private diagnostic 401', [
            'http_code' => $status,
            'response_headers' => ['WWW-Authenticate: Basic realm="private"'],
        ]);
    }

    /**
     * Exercise only the public gateway and MCP routes.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function post(string $path, array $data, int $status = 200): array
    {
        $this->client->request('POST', self::ORIGIN . $path, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->key,
            'CONTENT_TYPE' => 'application/json'], content: json_encode((object) $data, JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame($status);
        $body = $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('private', $body);

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }
}
