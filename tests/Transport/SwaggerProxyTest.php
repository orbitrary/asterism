<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Tests\Fixtures\TemporaryDirectory;
use cebe\openapi\Reader;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Check how both gateway transports publish and execute a synthetic Swagger operation. */
final class SwaggerProxyTest extends WebTestCase
{
    private const API = <<<'YAML'
        swagger: '2.0'
        info: {title: Notes, version: '1'}
        host: ignored.example.org
        schemes: [http]
        basePath: /ignored
        consumes: [application/json]
        produces: [application/xml, application/json]
        parameters:
          folder: {name: folder, in: path, required: true, type: string}
        definitions:
          Draft:
            type: object
            required: [text]
            properties:
              text: {type: string, minLength: 2, example: Demo}
        paths:
          /folders/{folder}/notes:
            parameters:
              - {$ref: '#/parameters/folder'}
            get: {operationId: browse, responses: {'200': {description: OK}}}
            put: {operationId: replace, responses: {'200': {description: OK}}}
            delete: {operationId: clear, responses: {'200': {description: OK}}}
            post:
              operationId: create
              parameters:
                - {name: labels, in: query, type: array, items: {type: string}}
                - {name: ids, in: query, type: array, items: {type: integer}, collectionFormat: multi}
                - {name: draft, in: body, required: true, schema: {$ref: '#/definitions/Draft'}}
              responses: {'201': {description: Created}}
        YAML;
    private const PATH = '/api/tools/nt_create';
    private const INPUT = [
        'folder' => 'My Files', 'labels' => ['a,b', 'c&d'], 'ids' => [1, 2], 'body' => ['text' => 'Hi'],
    ];

    private KernelBrowser $client;
    private MockHttpClient $http;
    private string $directory;

    /** Isolate the gateway configuration, upstream traffic and discovery cache. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $files = new Filesystem();
        $files->dumpFile($this->directory . '/notes.yml', self::API);
        $files->dumpFile($this->directory . '/gateway.yaml', <<<'YAML'
            settings: {policy: permit}
            users:
              - {id: alex, username: alex, token_hash: '%env(TEST_ALEX_HASH)%'}
            connections:
              - id: notes
                prefix: nt
                name: Notes
                type: openapi
                server: https://notes.example.org/v1
                specs: notes.yml
                tools:
                  - {name: create}
                  - {name: browse, state: hold}
                  - {name: replace, policy: deny}
                  - {name: clear, policy: hidden}
            YAML);
        $key = bin2hex(random_bytes(20));
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', $key);
        $this->client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer ' . $key]);
        $this->client->disableReboot();
        $loader = new ConfigLoader(new YamlFiles($this->directory, new ArrayAdapter()), 'gateway.yaml');
        self::getContainer()->set(ConfigLoader::class, $loader);
        self::getContainer()->set('cache.app', new ArrayAdapter());
        self::getContainer()->set('asterism.upstream_client', $this->http = new MockHttpClient());
        ManualDiscovery::publish(self::getContainer(), 'notes');
    }

    /** Discard the temporary verifier and documents. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** Validate the generated document and compare visibility with MCP on the same connection. */
    public function testLocalYamlContractAndAccess(): void
    {
        $this->client->request('GET', '/openapi.json');
        self::assertResponseIsSuccessful();
        $json = $this->client->getResponse()->getContent();
        self::assertTrue(Reader::readFromJson($json)->validate());
        $spec = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey(self::PATH, $spec['paths']);
        $schema = $spec['paths'][self::PATH]['post']['requestBody']['content']['application/json']['schema'];
        self::assertSame($schema, $this->mcp('help', ['tool' => 'nt_create'])['inputSchema']);
        self::assertSame(2, $schema['properties']['body']['properties']['text']['minLength']);
        self::assertSame(['nt_browse'], array_column($spec['x-held-tools'], 'name'));
        foreach (['nt_browse' => 403, 'nt_replace' => 404, 'nt_clear' => 404] as $name => $status) {
            $path = '/api/tools/' . $name;
            self::assertArrayNotHasKey($path, $spec['paths']);
            $arguments = ['folder' => 'test'];
            $error = $this->mcp('call', ['tool' => $name, 'arguments' => $arguments])['error'];
            self::assertSame(403 === $status ? 'tool_on_hold' : 'unknown_tool', $error);
            $this->client->jsonRequest('POST', $path, $arguments);
            self::assertResponseStatusCodeSame($status);
        }
        $this->client->jsonRequest('POST', self::PATH, ['body' => ['text' => 'x']] + self::INPUT);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** The configured base wins. CSV joins encoded values and multi repeats the key. */
    public function testRequestMapping(): void
    {
        $this->http->setResponseFactory(static function (
            string $method,
            string $url,
            array $options,
        ): JsonMockResponse {
            self::assertSame('POST', $method);
            self::assertContains('Accept: application/json, */*;q=0.1', $options['headers']);
            self::assertSame(
                'https://notes.example.org/v1/folders/My%20Files/notes?labels=a%2Cb,c%26d&ids=1&ids=2',
                $url,
            );
            self::assertSame(self::INPUT['body'], json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR));

            return new JsonMockResponse(['id' => 3], ['http_code' => 201]);
        });
        $result = $this->mcp('call', ['tool' => 'nt_create', 'arguments' => self::INPUT]);
        self::assertSame(['result' => ['id' => 3]], $result);
        $this->client->jsonRequest('POST', self::PATH, self::INPUT);
        self::assertResponseIsSuccessful();
        self::assertSame($result, json_decode($this->client->getResponse()->getContent(), true));
        self::assertSame(2, $this->http->getRequestsCount());
    }

    /** Remote YAML also works when the configured URL has no extension. */
    public function testFetchedYaml(): void
    {
        $config = $this->directory . '/gateway.yaml';
        file_put_contents($config, str_replace('notes.yml', '/schema', file_get_contents($config)));
        $response = new MockResponse(self::API, ['response_headers' => ['Content-Type: application/yaml']]);
        $this->http->setResponseFactory($response);
        ManualDiscovery::publish(self::getContainer(), 'notes');
        self::assertSame('nt_create', $this->mcp('help', ['tool' => 'nt_create'])['name']);
        self::assertSame('https://notes.example.org/v1/schema', $response->getRequestUrl());
        self::assertSame(1, $this->http->getRequestsCount());
    }

    /**
     * Invoke a gateway tool via MCP.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function mcp(string $name, array $arguments): array
    {
        $this->client->jsonRequest('POST', '/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ]);
        self::assertResponseIsSuccessful();

        return json_decode(
            $this->client->getResponse()->getContent(),
            true,
            flags: JSON_THROW_ON_ERROR,
        )['result']['structuredContent'];
    }
}
