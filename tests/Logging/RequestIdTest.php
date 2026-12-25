<?php

declare(strict_types=1);

namespace App\Tests\Logging;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Logging\RequestId;
use App\Logging\UpstreamClient;
use App\Tests\Fixtures\Upstreams;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Log\Logger;

/** Check the ID at the client, the application logger and the wire to the upstream. */
final class RequestIdTest extends WebTestCase
{
    /** A rejected request and an MCP tool call must have unrelated server-generated IDs. */
    public function testMcpTrace(): void
    {
        $client = self::createClient([], ['HTTP_X_REQUEST_ID' => 'private-client-value']);
        $client->disableReboot();
        $sent = [];
        $log = fopen('php://memory', 'w+');
        $logger = new Logger(LogLevel::INFO, $log);
        $upstream = new Upstreams(new MockClock());
        $upstream->onRequest = static function (array $options) use (&$sent): void {
            $sent[] = $options['normalized_headers']['x-request-id'] ?? [];
        };
        $container = self::getContainer();
        $container->set('logger', $logger);
        $container->set('cache.app', new ArrayAdapter());
        $container->set('asterism.upstream_client', $upstream->client());
        $files = new YamlFiles(__DIR__ . '/../Fixtures', new ArrayAdapter());
        $container->set(ConfigLoader::class, new ConfigLoader($files, 'mcp.yaml'));
        $key = bin2hex(random_bytes(24));
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', $key);
        try {
            $client->request('GET', '/openapi.json?private=private-query');
            self::assertResponseStatusCodeSame(401);
            $denied = $client->getResponse()->headers->get('X-Request-ID');
            self::assertMatchesRegularExpression('/^[a-f0-9]{24}$/', (string) $denied);
            self::assertSame([], $sent);
            ManualDiscovery::publish(self::getContainer(), 'git');
            $sent = [];

            $client->jsonRequest('POST', '/mcp', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'call', 'arguments' => ['tool' => 'gh_list_issues', 'arguments' => (object) []]],
            ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $key]);
            self::assertResponseIsSuccessful();
            $id = $client->getResponse()->headers->get('X-Request-ID');
            self::assertNotSame($denied, $id);
            rewind($log);
            $records = stream_get_contents($log);
            self::assertSame(1, substr_count($records, "request_id=$denied"));
            self::assertSame(2, substr_count($records, "request_id=$id"));
            self::assertStringContainsString('operation=call outcome=success', $records);
            self::assertStringNotContainsString($key, $records);
            self::assertStringNotContainsString('private-', $records);
            self::assertGreaterThanOrEqual(3, count($sent));
            self::assertSame(array_fill(0, count($sent), ["X-Request-ID: $id"]), $sent);
        } finally {
            fclose($log);
            unset($_SERVER['TEST_ALEX_HASH']);
        }
    }

    /** Preserve custom credentials with the same header name and keep CLI traffic free of web IDs. */
    public function testCustomHeaderAndCli(): void
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/mcp'));
        $ids = new RequestId($stack);
        $credential = new MockResponse();
        $cli = new MockResponse();
        $http = new UpstreamClient(new MockHttpClient([$credential, $cli]), $ids);
        $url = 'https://service.example.org/';
        self::assertNotNull($ids->current());
        $http->request('GET', $url, ['headers' => ['X-Request-Id' => 'custom-value']]);
        $headers = $credential->getRequestOptions()['normalized_headers'];
        self::assertSame(['X-Request-Id: custom-value'], $headers['x-request-id']);

        $stack->pop();
        $http->request('GET', $url);
        self::assertArrayNotHasKey('x-request-id', $cli->getRequestOptions()['normalized_headers']);
    }
}
