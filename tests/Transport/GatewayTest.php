<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Version;
use cebe\openapi\Reader;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Send real protocol messages through Symfony with no network or developer credentials. */
final class GatewayTest extends WebTestCase
{
    private KernelBrowser $client;
    private MockHttpClient $upstream;

    protected function setUp(): void
    {
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', str_repeat('a', 40));
        $_SERVER['TEST_SAM_HASH'] = hash('sha256', str_repeat('b', 40));
        $_SERVER['TEST_WEATHER_TOKEN'] = 'fixture-token';

        $this->client = self::createClient([], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . str_repeat('a', 40),
            'REMOTE_ADDR' => '192.0.2.' . random_int(1, 254),
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ]);
        $this->client->disableReboot();
        $files = new YamlFiles(__DIR__ . '/../Fixtures', new ArrayAdapter());
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, 'gateway.yaml'));
        $this->upstream = new MockHttpClient(new JsonMockResponse(['temperature' => 12]));
        self::getContainer()->set('asterism.upstream_client', $this->upstream);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH'], $_SERVER['TEST_SAM_HASH'], $_SERVER['TEST_WEATHER_TOKEN']);
        parent::tearDown();
    }

    /** Exercise the SDK handshake, discovery, search, help and actual HTTP mapping. */
    public function testFullMcpSession(): void
    {
        $init = $this->rpc('initialize', [
            'protocolVersion' => '2025-11-25',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]);
        self::assertSame('Asterism', $init['result']['serverInfo']['name']);
        self::assertSame(Version::current(), $init['result']['serverInfo']['version']);
        $this->client->jsonRequest('POST', '/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        self::assertResponseStatusCodeSame(202);
        $tools = $this->rpc('tools/list')['result']['tools'];
        self::assertEqualsCanonicalizing(['status', 'list', 'help', 'call', 'user'], array_column($tools, 'name'));
        self::assertSame('weather', $this->tool('list')['items'][0]['id']);
        self::assertSame('wt_forecast', $this->tool('list', ['search' => 'CiTy', 'limit' => 1])['items'][0]['name']);
        self::assertSame(['city'], $this->tool('help', ['tool' => 'wt_forecast'])['inputSchema']['required']);
        self::assertSame('alex', $this->tool('status')['id']);
        self::assertNotEmpty($this->tool('user')['activity']);
        self::assertSame(0, $this->upstream->getRequestsCount());

        $this->upstream->setResponseFactory(function (string $method, string $url, array $options) {
            self::assertSame('GET', $method);
            self::assertSame('https://weather.example.org/forecast?city=Berlin', $url);
            self::assertContains('Authorization: Bearer fixture-token', $options['headers']);

            return new JsonMockResponse(['temperature' => 12]);
        });
        $result = $this->tool('call', ['tool' => 'wt_forecast', 'arguments' => ['city' => 'Berlin']]);
        self::assertSame(12, $result['result']['temperature']);
        $service = $this->tool('status')['services'][0];
        self::assertTrue($service['credentials_configured']);
        self::assertSame('success', $service['last_call']['outcome']);
        self::assertSame(1, $this->upstream->getRequestsCount());
    }

    /** Whole JSON numbers select the same page across transports. Huge offsets stay past the last item. */
    public function testPageNumbers(): void
    {
        $page = $this->tool('list', ['limit' => 1.0, 'offset' => 0.0]);
        self::assertSame('weather', $page['items'][0]['id']);
        $this->client->jsonRequest('POST', '/api/list', ['limit' => 1.0, 'offset' => 1e20]);
        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode($this->client->getResponse()->getContent(), true)['items']);
        $this->client->jsonRequest('POST', '/api/list', ['limit' => 1.5]);
        self::assertResponseStatusCodeSame(400);
    }

    /** Compare visible contracts, including held and undisclosed operations. */
    public function testOpenApiAndAccess(): void
    {
        $this->client->request('GET', '/openapi.json');
        self::assertResponseIsSuccessful();
        $body = $this->client->getResponse()->getContent();
        $document = Reader::readFromJson($body);
        self::assertTrue($document->validate());
        self::assertSame('Asterism', $document->info->title);
        self::assertSame(Version::current(), $document->info->version);
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        foreach (['fixture-token', 'wt_forbidden', 'wt_secret', '/api/tools/wt_pending'] as $private) {
            self::assertStringNotContainsString($private, $body);
        }
        $spec = $this->tool('help', ['service' => 'weather']);
        self::assertSame('wt_pending', $spec['x-held-tools'][0]['name']);
        self::assertArrayHasKey('/api/tools/wt_forecast', $spec['paths']);
        self::assertSame(3, $this->tool('list', ['service' => 'weather'])['total']);

        $denied = ['wt_pending' => 403, 'wt_forbidden' => 404, 'wt_secret' => 404, 'wt_unknown' => 404];
        foreach ($denied as $name => $status) {
            $this->client->request(
                'POST',
                '/api/tools/' . $name,
                server: ['CONTENT_TYPE' => 'application/json'],
                content: '{}',
            );
            self::assertResponseStatusCodeSame($status);
            $rpc = $this->rpc('tools/call', [
                'name' => 'call',
                'arguments' => ['tool' => $name, 'arguments' => (object) []],
            ]);
            self::assertTrue($rpc['result']['isError']);
        }
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . str_repeat('b', 40));
        self::assertSame([], $this->tool('list')['items']);
        $this->client->jsonRequest('POST', '/api/tools/wt_forecast', ['city' => 'Berlin']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    /** Reject invalid inputs before any upstream side effect. */
    public function testMalformedAndUnauthorized(): void
    {
        $this->client->jsonRequest('POST', '/api/tools/wt_forecast', ['city' => '', 'extra' => 1]);
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', '/api/call', server: ['CONTENT_TYPE' => 'application/json'], content: '{');
        self::assertResponseStatusCodeSame(400);
        $this->client->jsonRequest('POST', '/mcp', [], ['HTTP_ORIGIN' => 'https://other.example.org']);
        self::assertResponseStatusCodeSame(403);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->client->request('GET', '/openapi.json');
        self::assertResponseStatusCodeSame(401);
        $this->client->jsonRequest('POST', '/mcp', []);
        self::assertResponseStatusCodeSame(401);
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    /** No credential fallback or automatic replay after a refused mutation. */
    public function testUpstreamRefusal(): void
    {
        $this->upstream->setResponseFactory(function (string $method, string $url, array $options) {
            self::assertSame('POST', $method);
            self::assertSame('https://weather.example.org/cities', $url);
            self::assertSame(0, $options['max_redirects']);
            self::assertContains('Authorization: Bearer fixture-token', $options['headers']);
            self::assertSame('{}', $options['body']);

            return new JsonMockResponse(['reason' => 'private'], ['http_code' => 403]);
        });
        $this->client->request(
            'POST',
            '/api/tools/wt_create',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{}',
        );
        self::assertResponseStatusCodeSame(502);
        self::assertSame('{"error":"upstream_rejected"}', $this->client->getResponse()->getContent());
        self::assertSame(1, $this->upstream->getRequestsCount());
    }

    /** Enforce identical body limits before either transport decodes a request. */
    public function testSizeLimits(): void
    {
        foreach (['/mcp', '/api/call'] as $path) {
            $this->client->jsonRequest('POST', $path, ['data' => str_repeat('x', 262144)]);
            self::assertResponseStatusCodeSame(413);
        }
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    /** An upstream that echoes JSON-escaped credentials must not reveal them. */
    public function testEscapedCredentialEcho(): void
    {
        $_SERVER['TEST_WEATHER_TOKEN'] = 'fixture/token';
        $this->upstream->setResponseFactory(new JsonMockResponse(['echo' => 'fixture/token']));
        $this->client->jsonRequest('POST', '/api/tools/wt_forecast', ['city' => 'Oslo']);
        self::assertResponseStatusCodeSame(502);
        self::assertSame('{"error":"unsafe_response"}', $this->client->getResponse()->getContent());
    }

    /** Readiness and authentication must fail after a configuration error. */
    public function testInvalidConfig(): void
    {
        $this->client->request('GET', '/readyz');
        self::assertResponseIsSuccessful();
        $_SERVER['TEST_ALEX_HASH'] = 'invalid';
        $this->client->request('GET', '/readyz');
        self::assertResponseStatusCodeSame(503);
        $this->client->request('GET', '/healthz');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/openapi.json');
        self::assertResponseStatusCodeSame(503);
    }

    /**
     * Send a single handshake-era JSON-RPC request.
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
     * Require a successful structured result from one of the five gateway tools.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function tool(string $name, array $args = []): array
    {
        $rpc = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $args]);
        self::assertArrayHasKey('structuredContent', $rpc['result'] ?? [], json_encode($rpc));

        return $rpc['result']['structuredContent'];
    }
}
