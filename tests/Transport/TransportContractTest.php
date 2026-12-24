<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Check the public wire contracts independently of the PHP definitions that generate both transports. */
final class TransportContractTest extends WebTestCase
{
    private const INPUTS = [
        'status' => [],
        'list' => ['service', 'search', 'detail', 'limit', 'offset'],
        'help' => ['service', 'tool'],
        'call' => ['tool', 'arguments'],
        'user' => ['action', 'service'],
    ];

    private KernelBrowser $client;
    private MockHttpClient $upstream;
    private string $reader;

    /** Use two local accounts with different grants in the same running gateway. */
    protected function setUp(): void
    {
        $writer = bin2hex(random_bytes(20));
        $this->reader = bin2hex(random_bytes(20));
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', $writer);
        $_SERVER['TEST_SAM_HASH'] = hash('sha256', $this->reader);
        $_SERVER['TEST_WEATHER_TOKEN'] = 'fixture-token';

        $this->client = self::createClient([], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $writer,
            'REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2)),
        ]);
        $this->client->disableReboot();
        $files = new YamlFiles(__DIR__ . '/../Fixtures', new ArrayAdapter());
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, 'gateway.yaml'));
        self::getContainer()->set('cache.app', new ArrayAdapter());
        self::getContainer()->set('asterism.upstream_client', $this->upstream = new MockHttpClient());
    }

    /** Discard synthetic credentials before the next test. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH'], $_SERVER['TEST_SAM_HASH'], $_SERVER['TEST_WEATHER_TOKEN']);
        parent::tearDown();
    }

    /** Keep the five default tools, parameter names and request shapes stable across discovery surfaces. */
    public function testDefaultContracts(): void
    {
        $tools = $this->request('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->result->tools;
        $compact = $this->request('/openapi.json?mode=compact');
        self::assertEqualsCanonicalizing(array_keys(self::INPUTS), array_column($tools, 'name'));
        self::assertEqualsCanonicalizing($tools, $this->call('help')->tools);
        self::assertCount(count(self::INPUTS), (array) $compact->paths);
        self::assertSame([], $compact->security[0]->bearer);
        self::assertSame('bearer', $compact->components->securitySchemes->bearer->scheme);

        foreach ($tools as $tool) {
            $name = $tool->name;
            $operation = $compact->paths->{'/api/' . $name}->post;
            self::assertSame($name, $operation->operationId);
            self::assertSame($tool->description, $operation->description);
            self::assertTrue($operation->requestBody->required);
            $schema = $operation->requestBody->content->{'application/json'}->schema;
            self::assertEquals($tool->inputSchema, $schema);
            self::assertSame('object', $schema->type);
            self::assertFalse($schema->additionalProperties);
            self::assertEqualsCanonicalizing(self::INPUTS[$name], array_keys((array) ($schema->properties ?? [])));
            self::assertEqualsCanonicalizing('call' === $name ? self::INPUTS[$name] : [], $schema->required ?? []);
        }
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    /**
     * Each transport must reject the same invalid requests before contacting an upstream.
     *
     * @param array<string, mixed> $arguments
     */
    #[TestWith(['status', ['extra' => true]])]
    #[TestWith(['list', ['limit' => 101]])]
    #[TestWith(['list', ['offset' => -1]])]
    #[TestWith(['list', ['detail' => 'raw']])]
    #[TestWith(['help', ['service' => '']])]
    #[TestWith(['call', ['tool' => 'wt_create']])]
    #[TestWith(['call', ['tool' => 'wt_create', 'arguments' => []]])]
    #[TestWith(['user', ['action' => 'delete']])]
    public function testInvalidInput(string $name, array $arguments): void
    {
        $rpc = $this->request('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ]);
        self::assertSame(-32602, $rpc->error->code);
        self::assertSame('invalid_arguments', $this->request('/api/' . $name, $arguments, 400)->error);
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    /** A proxied result keeps its JSON types in the direct, gateway and two MCP representations. */
    public function testCallResult(): void
    {
        $forecast = (object) ['alerts' => [], 'details' => new \stdClass(), 'temperature' => 0];
        $this->upstream->setResponseFactory(static fn () => new JsonMockResponse($forecast));
        $arguments = ['tool' => 'wt_forecast', 'arguments' => ['city' => 'Oslo']];
        $expected = (object) ['result' => $forecast];

        self::assertEquals($expected, $this->call('call', $arguments));
        self::assertEquals($expected, $this->request('/api/call', $arguments));
        self::assertEquals($expected, $this->request('/api/tools/wt_forecast', $arguments['arguments']));
        self::assertSame(3, $this->upstream->getRequestsCount());
    }

    /** Only permitted entries become HTTP paths. Held entries keep the same metadata as full MCP listings. */
    public function testServiceContractsFollowTheCaller(): void
    {
        $full = $this->request('/openapi.json');
        $service = $this->call('help', ['service' => 'weather']);
        $list = $this->call('list', ['service' => 'weather', 'detail' => 'full']);
        $entries = array_column($list->items, null, 'name');
        self::assertEqualsCanonicalizing(['wt_forecast', 'wt_create', 'wt_pending'], array_keys($entries));
        self::assertEquals([$entries['wt_pending']], $service->{'x-held-tools'});
        self::assertEquals($service->{'x-held-tools'}, $full->{'x-held-tools'});
        self::assertCount(2, (array) $service->paths);
        self::assertCount(count(self::INPUTS) + 2, (array) $full->paths);
        foreach (['wt_forecast', 'wt_create'] as $name) {
            $path = '/api/tools/' . $name;
            self::assertEquals($full->paths->$path, $service->paths->$path);
            $operation = $service->paths->$path->post;
            self::assertSame($name, $operation->operationId);
            self::assertSame($entries[$name]->description, $operation->description);
            $schema = $operation->requestBody->content->{'application/json'}->schema;
            self::assertEquals($entries[$name]->inputSchema, $schema);
        }

        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $this->reader);
        self::assertSame([], $this->call('list')->items);
        self::assertEquals($this->request('/openapi.json?mode=compact'), $this->request('/openapi.json'));
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    /**
     * Text-only clients must see the same contract as clients reading structured content.
     *
     * @param array<string, mixed> $arguments
     */
    private function call(string $name, array $arguments = []): \stdClass
    {
        $result = $this->request('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => (object) $arguments],
        ])->result;
        self::assertFalse($result->isError ?? false);
        $text = json_decode($result->content[0]->text, flags: JSON_THROW_ON_ERROR);
        self::assertEquals($result->structuredContent, $text);

        return $result->structuredContent;
    }

    /**
     * Preserve the distinction between empty JSON objects and lists when comparing contracts.
     *
     * @param array<string, mixed>|null $body
     */
    private function request(string $path, ?array $body = null, int $status = 200): \stdClass
    {
        if (null === $body) {
            $this->client->request('GET', $path);
        } else {
            $this->client->jsonRequest('POST', $path, $body);
        }
        self::assertResponseStatusCodeSame($status);
        $response = $this->client->getResponse();
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        return json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
    }
}
