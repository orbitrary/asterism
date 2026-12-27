<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Follow a personal credential through the browser and both call transports against a shared catalog.
 *
 * @phpstan-type CallResult array{result: array{operation: string}}|array{error: string, ...}
 */
final class PersonalCredentialFlowTest extends WebTestCase
{
    private const ORIGIN = 'https://gateway.example.org';
    private const UPSTREAM = 'https://api.example.org';
    private KernelBrowser $client;
    private string $directory;
    private string $key;
    /** @var array<string, string> */
    private array $tokens;
    /** @var list<string> */
    private array $requests = [];

    /** Keep a warm catalog across requests and intercept every upstream request. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $this->key = bin2hex(random_bytes(24));
        $this->tokens = ['first' => bin2hex(random_bytes(24)), 'second' => bin2hex(random_bytes(24))];
        $_SERVER['TEST_FLOW_HASH'] = hash('sha256', $this->key);
        (new Filesystem())->dumpFile($this->directory . '/gateway.yaml', <<<'YAML'
            settings: {public_url: 'https://gateway.example.org'}
            users:
              - {id: alex, username: Alex, token_hash: '%env(TEST_FLOW_HASH)%'}
            connections:
              - id: api
                name: API
                prefix: api
                type: openapi
                server: https://api.example.org
                policy: permit
                discovery: {interval: 0}
                auth: {type: bearer, providers: [{type: personal}]}
            YAML);
        $this->client = self::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2))]);
        $this->client->disableReboot();
        $vault = new Vault($this->directory . '/vault', base64_encode(random_bytes(32)));
        $files = new YamlFiles($this->directory, new ArrayAdapter());
        $container = self::getContainer();
        $container->set(Vault::class, $vault);
        $container->set(ConfigLoader::class, new ConfigLoader($files, 'gateway.yaml', $vault));
        $container->set('cache.app', new FilesystemAdapter(directory: $this->directory . '/cache'));
        $container->set('asterism.upstream_client', new MockHttpClient($this->upstream(...)));
    }

    /** Discard the profile, encrypted records and cached contracts. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_FLOW_HASH']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** Unavailable storage yields the same tool error for reads, setup and deletion on both transports. */
    #[TestWith(['credentials'])]
    #[TestWith(['credential_start'])]
    #[TestWith(['credential_delete'])]
    public function testVaultUnavailable(string $action): void
    {
        $vault = $this->directory . '/vault';
        mkdir($vault);
        chmod($vault, 0755);
        $args = 'credentials' === $action ? ['action' => $action] : ['action' => $action, 'service' => 'api'];
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->key];
        $this->client->jsonRequest('POST', self::ORIGIN . '/api/user', $args, $headers);
        self::assertResponseStatusCodeSame(503);
        self::assertResponseHasHeader('Retry-After');
        $http = $this->response();
        $this->client->jsonRequest('POST', self::ORIGIN . '/mcp', [
            'jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1,
            'params' => ['name' => 'user', 'arguments' => $args],
        ], $headers);
        self::assertResponseIsSuccessful();
        $mcp = $this->response()['result'] ?? [];
        $error = ['error' => 'credentials_unavailable'];
        self::assertSame([$error, $error], [$http, $mcp['structuredContent'] ?? null]);
        self::assertTrue($mcp['isError']);
        self::assertSame($error['error'], $mcp['content'][0]['text']);
        self::assertSame([], $this->requests);
    }

    /** A single admin publication survives personal credential changes and upstream refusals. */
    public function testPersonalCredentialLifecycle(): void
    {
        self::assertSame('discovery_required', $this->document()['x-unavailable']['api']);
        self::assertSame([], $this->requests);
        ManualDiscovery::publish(self::getContainer(), 'api');
        $this->assertMissing('first');
        $this->save('first');
        $this->assertAccess('first');
        $this->save('second');
        $this->assertAccess('second');
        self::assertSame(['error' => 'upstream_rejected'], $this->call('first'));
        self::assertSame(['error' => 'upstream_rejected'], $this->direct('first', 502));

        $deleted = $this->mcp('user', ['action' => 'credential_delete', 'service' => 'api']);
        self::assertTrue($deleted['deleted']);
        $this->assertMissing('second');
        self::assertSame([
            'discover', 'first:first', 'first:first', 'second:second', 'second:second', 'second:first', 'second:first',
        ], $this->requests);
    }

    /** Both clients receive the same setup action without probing a protected destination. */
    private function assertMissing(string $name): void
    {
        $expected = ['error' => 'credentials_required', 'service' => 'api', 'action' => 'credential_start'];
        self::assertSame($expected, $this->call($name));
        self::assertSame($expected, $this->direct($name, 403));
        self::assertFalse($this->mcp('user', ['action' => 'credentials'])['services'][0]['stored']);
        $this->assertCatalog();
    }

    /** Both operations remain visible independently of which one the upstream will authorize. */
    private function assertCatalog(): void
    {
        $spec = $this->document();
        self::assertSame([], $spec['x-unavailable']);
        $paths = preg_grep('~^/api/tools/~', array_keys($spec['paths']));
        self::assertSame(['/api/tools/api_first', '/api/tools/api_second'], array_values($paths));
        $list = $this->mcp('list', ['service' => 'api']);
        self::assertSame(['api_first', 'api_second'], array_column($list['items'], 'name'));
    }

    /** Open the link returned by MCP and submit the real form with its browser challenge. */
    private function save(string $name): void
    {
        $grant = $this->mcp('user', ['action' => 'credential_start', 'service' => 'api']);
        self::assertSame(self::ORIGIN . '/credentials', $grant['url']);
        $page = $this->client->request('GET', $grant['url']);
        self::assertResponseIsSuccessful();
        $this->client->submit($page->filterXPath('//form')->form(), [
            'service' => $grant['service'],
            'code' => $grant['code'],
            'key' => $this->key,
            'token' => $this->tokens[$name],
        ], ['HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->mcp('user', ['action' => 'credentials'])['services'][0]['stored']);
    }

    /** Calls on both transports use the current personal token immediately. */
    private function assertAccess(string $name): void
    {
        $this->assertCatalog();
        $result = ['result' => ['operation' => $name]];
        self::assertSame($result, $this->call($name));
        self::assertSame($result, $this->direct($name, 200));
    }

    /**
     * The specification is public. Each synthetic service token is valid for just one operation.
     *
     * @param array{normalized_headers: array<string, list<string>>, ...} $options
     */
    private function upstream(string $method, string $url, array $options): JsonMockResponse
    {
        self::assertSame('GET', $method);
        $auth = $options['normalized_headers']['authorization'] ?? [];
        if (self::UPSTREAM . '/openapi.json' === $url) {
            self::assertSame([], $auth);
            $this->requests[] = 'discover';
            $paths = [];
            foreach (array_keys($this->tokens) as $operation) {
                $paths['/' . $operation]['get'] = [
                    'operationId' => $operation, 'responses' => ['200' => ['description' => 'OK']],
                ];
            }

            return new JsonMockResponse([
                'openapi' => '3.0.3', 'info' => ['title' => 'Test', 'version' => '1'], 'paths' => $paths,
            ]);
        }
        $name = array_find_key(
            $this->tokens,
            static fn (string $token) => ['Authorization: Bearer ' . $token] === $auth,
        );
        self::assertNotNull($name, 'Expected one personal credential on the upstream request.');
        $operation = basename($url);
        self::assertSame(self::UPSTREAM . '/' . $operation, $url);
        $this->requests[] = $name . ':' . $operation;
        if ($operation !== $name) {
            return new JsonMockResponse([], ['http_code' => 403]);
        }

        return new JsonMockResponse(['operation' => $operation]);
    }

    /**
     * Inspect the full document for this local caller.
     *
     * @return array{paths: array<string, array<string, mixed>>, 'x-unavailable': array<string, string>, ...}
     */
    private function document(): array
    {
        $this->client->request('GET', self::ORIGIN . '/openapi.json', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->key,
        ]);
        self::assertResponseIsSuccessful();

        return $this->response();
    }

    /**
     * Reuse a client-side tool name even after its credential is gone.
     *
     * @return CallResult
     */
    private function call(string $name): array
    {
        return $this->mcp('call', ['tool' => 'api_' . $name, 'arguments' => (object) []]);
    }

    /**
     * Send the same empty argument object through the direct route.
     *
     * @return CallResult
     */
    private function direct(string $name, int $status): array
    {
        $this->client->request('POST', self::ORIGIN . '/api/tools/api_' . $name, server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->key, 'CONTENT_TYPE' => 'application/json',
        ], content: '{}');
        self::assertResponseStatusCodeSame($status);

        return $this->response();
    }

    /**
     * Send only the local API key in the gateway request header.
     *
     * @param array<string, string|\stdClass> $arguments
     * @return array<string, mixed>
     */
    private function mcp(string $tool, array $arguments): array
    {
        $this->client->jsonRequest('POST', self::ORIGIN . '/mcp', [
            'jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1,
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->key]);
        self::assertResponseIsSuccessful();

        return $this->response()['result']['structuredContent'];
    }

    /**
     * Detect credential disclosure without printing the submitted values on test failure.
     *
     * @return array<string, mixed>
     */
    private function response(): array
    {
        $body = $this->client->getResponse()->getContent();
        $exposed = array_any(
            [$this->key, ...$this->tokens],
            static fn (string $secret) => str_contains($body, $secret),
        );
        self::assertFalse($exposed, 'Credential disclosed in a gateway response.');

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }
}
