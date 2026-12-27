<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Tests\Fixtures\TemporaryDirectory;
use cebe\openapi\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Exercise the operator's bindings on every caller path to the same imported operation. */
final class FixedArgumentsTest extends WebTestCase
{
    private const NAME = 'tr_create_issue';
    private const PATH = '/api/tools/' . self::NAME;
    private const CONFIG = <<<'YAML'
        settings: {policy: permit}
        users:
          - {id: alex, username: alex, token_hash: '%env(TEST_ALEX_HASH)%'}
        connections:
          - id: tracker
            prefix: tr
            name: Tracker
            type: openapi
            server: https://tracker.example.org/v1
            specs: issues.yaml
            discovery: {interval: 0}
            tools:
              - name: create_issue
                fixed: {project: internal, body: {title: Weekly review}}
                expose: [/body/labels]
        tools:
          - prefix: pub
            name: submit
            description: Submit a review
            inputSchema:
              type: object
              additionalProperties: false
              properties: {draft: {type: object}}
              required: [draft]
            steps:
              - {id: submit, tool: tr_create_issue, arguments: {body: '{input.draft}'}}
        YAML;

    private string $directory;
    private KernelBrowser $client;
    private MockHttpClient $http;

    /** Keep configuration reloads and the discovery cache local to each test. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $files = new Filesystem();
        $files->copy(__DIR__ . '/../../docs/examples/issues.yaml', $this->directory . '/issues.yaml');
        $files->dumpFile($this->directory . '/gateway.yaml', self::CONFIG);
        $key = bin2hex(random_bytes(20));
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', $key);
        $this->client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer ' . $key]);
        $this->client->disableReboot();
        $loader = new ConfigLoader(new YamlFiles($this->directory, new ArrayAdapter()), 'gateway.yaml');
        self::getContainer()->set(ConfigLoader::class, $loader);
        self::getContainer()->set('cache.app', new ArrayAdapter());
        self::getContainer()->set('asterism.upstream_client', $this->http = new MockHttpClient());
        ManualDiscovery::publish(self::getContainer(), 'tracker');
    }

    /** Discard the temporary verifier and profile. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** The path, title and unapproved notification toggle stay outside the published contract. */
    public function testPublishedContract(): void
    {
        $this->client->request('GET', '/openapi.json');
        self::assertResponseIsSuccessful();
        $json = $this->client->getResponse()->getContent();
        self::assertTrue(Reader::readFromJson($json)->validate());
        self::assertStringNotContainsString('Weekly review', $json);
        $paths = json_decode($json, true, flags: JSON_THROW_ON_ERROR)['paths'];
        $schema = $paths[self::PATH]['post']['requestBody']['content']['application/json']['schema'];
        self::assertSame($schema, $this->mcp('help', ['tool' => self::NAME])['inputSchema']);
        self::assertFalse($schema['additionalProperties']);
        self::assertArrayNotHasKey('required', $schema);
        self::assertSame(['body'], array_keys($schema['properties']));
        $body = $schema['properties']['body'];
        self::assertFalse($body['additionalProperties']);
        self::assertArrayNotHasKey('required', $body);
        self::assertSame(['labels'], array_keys($body['properties']));
        self::assertSame(10, $body['properties']['labels']['maxItems']);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** Omitted objects receive fixed fields. Caller arrays survive direct and workflow calls unchanged. */
    public function testBoundRequests(): void
    {
        $responses = [new JsonMockResponse(['id' => 1]), new JsonMockResponse(['id' => 2]), new JsonMockResponse([])];
        $this->http->setResponseFactory($responses);
        $result = $this->mcp('call', ['tool' => self::NAME, 'arguments' => new \stdClass()]);
        self::assertSame(['id' => 1], $result['result']);
        $draft = ['labels' => ['blue', 'green']];
        $this->client->jsonRequest('POST', self::PATH, ['body' => $draft]);
        self::assertResponseIsSuccessful();
        $result = $this->mcp('pub_submit', ['draft' => $draft]);
        self::assertSame(['submit'], $result['completed']);
        self::assertSame(3, $this->http->getRequestsCount());
        foreach ($responses as $index => $response) {
            self::assertSame('POST', $response->getRequestMethod());
            self::assertSame('https://tracker.example.org/v1/projects/internal/issues', $response->getRequestUrl());
            $body = json_decode($response->getRequestOptions()['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertEquals(['title' => 'Weekly review'] + (0 === $index ? [] : $draft), $body);
        }
    }

    /** @param array<string, mixed> $arguments Invalid caller fields must never reach the upstream. */
    #[DataProvider('overrides')]
    public function testRejectedArguments(array $arguments): void
    {
        $result = $this->mcp('call', ['tool' => self::NAME, 'arguments' => $arguments]);
        self::assertSame('invalid_arguments', $result['error']);
        $this->client->jsonRequest('POST', self::PATH, $arguments);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function overrides(): iterable
    {
        yield 'same path value' => [['project' => 'internal']];
        yield 'same nested value' => [['body' => ['title' => 'Weekly review']]];
        yield 'new nested value' => [['body' => ['title' => 'Changed']]];
        yield 'replace object' => [['body' => 42]];
        yield 'unapproved optional parameter' => [['notify' => true]];
        yield 'invalid exposed item' => [['body' => ['labels' => ['']]]];
    }

    /** Workflow steps must validate their mapped arguments against the same restricted contract. */
    public function testWorkflowCannotOverride(): void
    {
        $result = $this->mcp('pub_submit', ['draft' => ['title' => 'Changed']]);
        self::assertSame('workflow_failed', $result['error']);
        self::assertSame('invalid_arguments', $result['cause']);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** A cached listing cannot bypass a policy change or a new binding. */
    public function testReconfigureCachedTool(): void
    {
        $input = ['tool' => self::NAME, 'arguments' => new \stdClass()];
        $this->mcp('help', ['tool' => self::NAME]);
        $rules = [
            'state: hold' => 'tool_on_hold',
            'policy: deny' => 'unknown_tool',
            'policy: hidden' => 'unknown_tool',
        ];
        foreach ($rules as $rule => $error) {
            $config = str_replace('fixed:', "$rule\n        fixed:", self::CONFIG);
            file_put_contents($this->directory . '/gateway.yaml', $config);
            self::assertSame($error, $this->mcp('call', $input)['error']);
        }
        self::assertSame(0, $this->http->getRequestsCount());
        $updated = str_replace('internal', 'external', self::CONFIG);
        file_put_contents($this->directory . '/gateway.yaml', $updated);
        $this->http->setResponseFactory($response = new JsonMockResponse(['id' => 3]));
        self::assertSame(['id' => 3], $this->mcp('call', $input)['result']);
        self::assertSame('https://tracker.example.org/v1/projects/external/issues', $response->getRequestUrl());
    }

    /**
     * @param array<string, mixed> $arguments Arguments sent through the real MCP transport.
     * @return array<string, mixed> Structured tool outcome.
     */
    private function mcp(string $name, array $arguments): array
    {
        $this->client->jsonRequest('POST', '/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ]);
        self::assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)
            ['result']['structuredContent'];
    }
}
