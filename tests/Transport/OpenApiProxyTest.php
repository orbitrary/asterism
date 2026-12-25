<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use cebe\openapi\Reader;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Send the same imported operations through MCP and the authenticated HTTP endpoints. */
final class OpenApiProxyTest extends WebTestCase
{
    private KernelBrowser $client;
    private MockHttpClient $http;
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/asterism-' . bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->copy(__DIR__ . '/../../docs/examples/openapi.yaml', $this->root . '/gateway.yaml');
        $files->copy(__DIR__ . '/../../docs/examples/issues.yaml', $this->root . '/asterism/issues.yaml');
        $_SERVER['ASTERISM_ALEX_HASH'] = hash('sha256', str_repeat('a', 40));
        $this->client = self::createClient([], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . str_repeat('a', 40),
            'REMOTE_ADDR' => '198.51.100.' . random_int(1, 254),
        ]);
        $this->client->disableReboot();
        $loader = new ConfigLoader(new YamlFiles($this->root, new ArrayAdapter()), 'gateway.yaml');
        self::getContainer()->set(ConfigLoader::class, $loader);
        $this->http = new MockHttpClient();
        self::getContainer()->set('asterism.upstream_client', $this->http);
        ManualDiscovery::publish(self::getContainer(), 'tracker', 'local-alex');
    }

    protected function tearDown(): void
    {
        unset($_SERVER['ASTERISM_ALEX_HASH']);
        (new Filesystem())->remove($this->root);
        parent::tearDown();
    }

    /** Inspect, hold, release and revoke an imported POST without clearing the cache. */
    public function testPolicyChanges(): void
    {
        $this->client->request('GET', '/openapi.json');
        self::assertResponseIsSuccessful();
        $body = $this->client->getResponse()->getContent();
        self::assertTrue(Reader::readFromJson($body)->validate());
        self::assertStringNotContainsString('tracker.example.org', $body);
        $spec = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('/api/tools/tr_list_issues', $spec['paths']);
        self::assertArrayNotHasKey('/api/tools/tr_create_issue', $spec['paths']);
        self::assertSame('tr_create_issue', $spec['x-held-tools'][0]['name']);
        $input = ['project' => 'My Space', 'body' => ['title' => 'Test', 'labels' => ['a', 'b']]];
        $this->client->jsonRequest('POST', '/api/tools/tr_create_issue', $input);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(
            'tool_on_hold',
            $this->mcp('call', ['tool' => 'tr_create_issue', 'arguments' => $input])['error'],
        );
        self::assertSame(0, $this->http->getRequestsCount());

        $file = $this->root . '/gateway.yaml';
        $original = file_get_contents($file);
        file_put_contents($file, str_replace('state: hold', 'policy: inherit', $original));
        $this->checkPermittedPost($input);

        foreach (['deny: [developers]', 'policy: hidden'] as $restriction) {
            file_put_contents($file, str_replace('state: hold', $restriction, $original));
            self::assertSame('unknown_tool', $this->mcp('help', ['tool' => 'tr_create_issue'])['error']);
            $this->client->jsonRequest('POST', '/api/tools/tr_create_issue', $input);
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame(2, $this->http->getRequestsCount());
    }

    /**
     * Validation failures cannot send traffic. Defaults are annotations, never injected arguments.
     *
     * @param array{project: string, body: array{title: string, labels: list<string>}} $input
     */
    private function checkPermittedPost(array $input): void
    {
        $this->client->jsonRequest('POST', '/api/tools/tr_create_issue', [
            'project' => 'a',
            'body' => ['title' => 'test', 'labels' => [1]],
        ]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->http->getRequestsCount());

        $this->http->setResponseFactory(function (string $method, string $url, array $options) use ($input) {
            self::assertSame('POST', $method);
            self::assertSame('https://tracker.example.org/v1/projects/My%20Space/issues', $url);
            self::assertSame($input['body'], json_decode($options['body'], true));
            self::assertStringNotContainsString('Authorization:', implode(' ', $options['headers']));

            return new JsonMockResponse(['created' => true], ['http_code' => 201]);
        });
        $result = $this->mcp('call', ['tool' => 'tr_create_issue', 'arguments' => $input]);
        self::assertTrue($result['result']['created']);
        $this->client->jsonRequest('POST', '/api/tools/tr_create_issue', $input);
        self::assertResponseIsSuccessful();
        self::assertSame($result, json_decode($this->client->getResponse()->getContent(), true));
    }

    /** Validate a string format before making an upstream request. */
    public function testInvalidDate(): void
    {
        $path = $this->root . '/asterism/issues.yaml';
        file_put_contents($path, str_replace('enum: [open, closed]', 'format: date', file_get_contents($path)));
        ManualDiscovery::publish(self::getContainer(), 'tracker', 'local-alex');
        $this->client->jsonRequest('POST', '/api/tools/tr_list_issues', ['project' => 'a', 'state' => 'tomorrow']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** A changed local document invalidates the listing until the next manual refresh. */
    public function testSpecificationReload(): void
    {
        file_put_contents($this->root . '/gateway.yaml', "    discovery: {interval: 0}\n", FILE_APPEND);
        self::assertSame(2, $this->mcp('list', ['service' => 'tracker'])['total']);
        $file = $this->root . '/asterism/issues.yaml';
        file_put_contents($file, str_replace('list_issues', 'list_projects', file_get_contents($file)));
        self::assertSame('discovery_required', $this->mcp('help', ['tool' => 'tr_list_issues'])['error']);
        ManualDiscovery::publish(self::getContainer(), 'tracker', 'local-alex');
        self::assertSame('unknown_tool', $this->mcp('help', ['tool' => 'tr_list_issues'])['error']);
        self::assertSame('tr_list_projects', $this->mcp('help', ['tool' => 'tr_list_projects'])['name']);
        file_put_contents($file, 'invalid: document');
        $this->client->jsonRequest('POST', '/api/tools/tr_list_projects', ['project' => 'foo']);
        self::assertResponseStatusCodeSame(503);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** The caller cannot select a destination through the spec or a client header. */
    public function testRemoteSpec(): void
    {
        $file = $this->root . '/gateway.yaml';
        $_SERVER['TRACKER_TEST_SERVICE'] = bin2hex(random_bytes(20));
        try {
            file_put_contents($file, str_replace(
                'specs: asterism/issues.yaml',
                "auth: {type: bearer, credentials: '%env(TRACKER_TEST_SERVICE)%'}",
                file_get_contents($file),
            ));
            $this->http->setResponseFactory($this->response(...));
            self::assertSame('tracker', $this->mcp('list', [])['items'][0]['id']);
            self::assertSame(0, $this->http->getRequestsCount());
            ManualDiscovery::publish(self::getContainer(), 'tracker', 'local-alex');
            $schema = $this->mcp('help', ['tool' => 'tr_list_issues'])['inputSchema'];
            self::assertSame(['open', 'closed'], $schema['properties']['state']['enum']);
            $this->client->jsonRequest('POST', '/api/tools/tr_list_issues', ['project' => 'abc', 'state' => 'other']);
            self::assertResponseStatusCodeSame(400);
            $result = $this->mcp('call', [
                'tool' => 'tr_list_issues',
                'arguments' => ['project' => 'abc', 'state' => 'open'],
            ]);
            self::assertSame(['item'], $result['result']);
            self::assertSame(2, $this->http->getRequestsCount());
        } finally {
            unset($_SERVER['TRACKER_TEST_SERVICE']);
        }
    }

    /**
     * Model an untrusted JSON document with an unrelated server URL.
     *
     * @param array{headers: list<string>, max_redirects: int, ...} $options
     */
    private function response(string $method, string $url, array $options): JsonMockResponse
    {
        self::assertSame('GET', $method);
        self::assertContains('Authorization: Bearer ' . $_SERVER['TRACKER_TEST_SERVICE'], $options['headers']);
        self::assertSame(0, $options['max_redirects']);
        if ('https://tracker.example.org/v1/openapi.json' === $url) {
            $spec = \Symfony\Component\Yaml\Yaml::parseFile($this->root . '/asterism/issues.yaml');
            $spec['servers'] = [['url' => 'https://other.example.org']];

            return new JsonMockResponse($spec);
        }
        self::assertSame('https://tracker.example.org/v1/projects/abc/issues?state=open', $url);

        return new JsonMockResponse(['item']);
    }

    /**
     * Invoke a gateway tool via the SDK transport.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function mcp(string $name, array $arguments): array
    {
        $this->client->jsonRequest('POST', '/mcp', [
            'jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1,
            'params' => ['name' => $name, 'arguments' => (object) $arguments],
        ]);
        self::assertResponseIsSuccessful();

        return json_decode(
            $this->client->getResponse()->getContent(),
            true,
            flags: JSON_THROW_ON_ERROR,
        )['result']['structuredContent'];
    }
}
