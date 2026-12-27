<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\TemporaryDirectory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Yaml\Yaml;

/** Compare published workflow access through MCP and authenticated HTTP routes. */
final class WorkflowTransportTest extends WebTestCase
{
    private KernelBrowser $client;
    private MockHttpClient $upstream;
    private string $directory;
    /** @var array{city: string, meta: \stdClass, tags: list<string>} */
    private array $input;

    protected function setUp(): void
    {
        $this->input = ['city' => 'Berlin', 'meta' => (object) [], 'tags' => []];
        $this->directory = TemporaryDirectory::path();
        (new Filesystem())->mkdir($this->directory);
        $this->configure('devs');
        $_SERVER['TEST_DEV_HASH'] = hash('sha256', str_repeat('d', 40));
        $_SERVER['TEST_GUEST_HASH'] = hash('sha256', str_repeat('g', 40));
        $this->client = self::createClient([], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . str_repeat('d', 40),
            'REMOTE_ADDR' => '192.0.2.' . random_int(1, 254),
        ]);
        $this->client->disableReboot();
        $files = new YamlFiles($this->directory, new ArrayAdapter());
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, 'gateway.yaml'));
        $this->upstream = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ): JsonMockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://weather.example.org/forecast', $url);

            return new JsonMockResponse(json_decode($options['body'], flags: JSON_THROW_ON_ERROR));
        });
        self::getContainer()->set('asterism.upstream_client', $this->upstream);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['TEST_DEV_HASH'], $_SERVER['TEST_GUEST_HASH']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** Only the root workflow is published directly. The virtual copy requires call or its HTTP path. */
    public function testPublicationAndExecution(): void
    {
        $tools = array_column($this->rpc('tools/list')['result']['tools'], null, 'name');
        self::assertEqualsCanonicalizing(
            ['status', 'list', 'help', 'call', 'user', 'pub_forecast'],
            array_keys($tools),
        );
        self::assertEquals($tools, array_column($this->tool('help')['tools'], null, 'name'));
        $paths = $this->specification()['paths'];
        self::assertArrayHasKey('/api/tools/vt_forecast', $paths);
        $schema = $paths['/api/tools/pub_forecast']['post']['requestBody']['content']['application/json']['schema'];
        self::assertEquals($schema, $tools['pub_forecast']['inputSchema']);
        self::assertEquals($schema, $this->tool('help', ['tool' => 'pub_forecast'])['inputSchema']);
        self::assertSame('vt_forecast', $this->tool('list', ['service' => 'virtual'])['items'][0]['name']);

        $direct = $this->tool('pub_forecast', $this->input);
        $virtual = $this->tool('call', ['tool' => 'vt_forecast', 'arguments' => $this->input]);
        self::assertSame('Berlin', $direct['result']['city']);
        self::assertSame($direct['result'], $virtual['result']);
        $this->client->jsonRequest('POST', '/api/tools/pub_forecast', $this->input);
        self::assertResponseIsSuccessful();
        self::assertEquals((object) $this->input, json_decode($this->client->getResponse()->getContent())->result);
        self::assertSame(3, $this->upstream->getRequestsCount());
    }

    /** Required fields with defaults must still be sent by the caller. */
    public function testDefaultsAndJsonTypes(): void
    {
        $missing = ['meta' => (object) [], 'tags' => []];
        $rpc = $this->rpc('tools/call', ['name' => 'pub_forecast', 'arguments' => $missing]);
        self::assertSame(-32602, $rpc['error']['code']);
        $this->client->jsonRequest('POST', '/api/tools/pub_forecast', $missing);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->upstream->getRequestsCount());
        $this->tool('pub_forecast', $this->input);
        $result = json_decode($this->client->getResponse()->getContent())->result->structuredContent->result;
        self::assertEquals(new \stdClass(), $result->meta);
        self::assertSame([], $result->tags);
    }

    /** Tool-level gates cover named calls, generic calls and bookmarked HTTP URLs. */
    public function testRestrictionsAndRevocation(): void
    {
        $spec = $this->specification();
        self::assertArrayHasKey('/api/tools/pub_forecast', $spec['paths']);
        self::assertSame(['wait_forecast'], array_column($spec['x-held-tools'], 'name'));
        self::assertSame('hold', $this->tool('help', ['tool' => 'wait_forecast'])['access']);
        $this->assertInaccessible('wait_forecast', 403, 'tool_on_hold');
        $this->assertInaccessible('hid_forecast', 404, 'unknown_tool');
        $this->configure('admins');
        $this->assertInaccessible('pub_forecast', 404, 'unknown_tool');
        self::assertArrayNotHasKey('/api/tools/pub_forecast', $this->specification()['paths']);
        $this->configure('devs');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . str_repeat('g', 40));
        $tools = array_column($this->rpc('tools/list')['result']['tools'], null, 'name');
        self::assertEqualsCanonicalizing(['status', 'list', 'help', 'call', 'user'], array_keys($tools));
        self::assertEquals($tools, array_column($this->tool('help')['tools'], null, 'name'));
        self::assertArrayNotHasKey('/api/tools/pub_forecast', $this->specification()['paths']);
        $this->assertInaccessible('pub_forecast', 404, 'unknown_tool');
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    /** Denied and held tools must not be callable by any transport. */
    private function assertInaccessible(string $name, int $status, string $code): void
    {
        $named = $this->rpc('tools/call', ['name' => $name, 'arguments' => $this->input]);
        self::assertSame(-32602, $named['error']['code']);
        $proxied = $this->rpc('tools/call', [
            'name' => 'call',
            'arguments' => ['tool' => $name, 'arguments' => $this->input],
        ]);
        self::assertTrue($proxied['result']['isError']);
        self::assertSame($code, $proxied['result']['structuredContent']['error']);
        $this->client->jsonRequest('POST', '/api/tools/' . $name, $this->input);
        self::assertResponseStatusCodeSame($status);
    }

    /**
     * Read this caller's HTTP contract.
     *
     * @return array{paths: array<string, array<string, mixed>>, 'x-held-tools': list<array{name: string, ...}>, ...}
     */
    private function specification(): array
    {
        $this->client->request('GET', '/openapi.json');
        self::assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Send a single JSON-RPC request to the actual SDK transport.
     *
     * @param array<string, mixed> $params
     * @return array{result?: array<string, mixed>, error?: array{code: int, ...}, ...}
     */
    private function rpc(string $method, array $params = []): array
    {
        $this->client->jsonRequest('POST', '/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params,
        ], ['HTTP_ACCEPT' => 'application/json, text/event-stream']);
        self::assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Return a successful MCP tool result.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments = []): array
    {
        $reply = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        self::assertFalse($reply['result']['isError'] ?? false, json_encode($reply));

        return $reply['result']['structuredContent'];
    }

    /** Rewrite the workflow grant to simulate revocation without a container restart. */
    private function configure(string $group): void
    {
        $schema = [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['city', 'meta', 'tags'],
            'properties' => [
                'city' => ['type' => 'string', 'default' => 'Paris'],
                'meta' => ['type' => 'object', 'properties' => ['unit' => ['type' => 'string', 'default' => 'C']]],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ];
        $tool = ['name' => 'forecast', 'description' => 'Weather', 'inputSchema' => $schema];
        $workflow = $tool + ['steps' => [['id' => 'first', 'tool' => 'wt_forecast', 'arguments' => [
            'city' => '{input.city}', 'meta' => '{input.meta}', 'tags' => '{input.tags}',
        ]]]];
        $config = [
            'users' => [
                [
                    'id' => 'dev',
                    'username' => 'dev',
                    'groups' => ['devs'],
                    'token_hash' => '%env(TEST_DEV_HASH)%',
                ],
                [
                    'id' => 'guest',
                    'username' => 'guest',
                    'groups' => ['guests'],
                    'token_hash' => '%env(TEST_GUEST_HASH)%',
                ],
            ],
            'connections' => [
                [
                    'id' => 'weather',
                    'type' => 'http',
                    'name' => 'Weather',
                    'prefix' => 'wt',
                    'policy' => 'permit',
                    'server' => 'https://weather.example.org',
                    'tools' => [$tool + ['method' => 'POST', 'path' => '/forecast']],
                ],
                [
                    'id' => 'virtual',
                    'type' => 'virtual',
                    'name' => 'Workflow',
                    'prefix' => 'vt',
                    'permit' => ['devs'],
                    'tools' => [$workflow],
                ],
            ],
            'tools' => [
                $workflow + ['prefix' => 'pub', 'permit' => [$group]],
                $workflow + ['prefix' => 'wait', 'permit' => ['devs'], 'state' => 'hold'],
                $workflow + ['prefix' => 'hid', 'policy' => 'hidden'],
            ],
        ];
        file_put_contents($this->directory . '/gateway.yaml', Yaml::dump($config, 12));
    }
}
