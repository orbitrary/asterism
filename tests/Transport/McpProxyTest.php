<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Tests\Fixtures\TemporaryDirectory;
use App\Tests\Fixtures\Upstreams;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** A large upstream catalog must stay behind the same small MCP interface. */
final class McpProxyTest extends WebTestCase
{
    /** A workflow may read an MCP text result without exposing SDK objects or additional tools. */
    public function testWorkflowWithMcp(): void
    {
        $root = TemporaryDirectory::path();
        $files = new Filesystem();
        $files->copy(__DIR__ . '/../Fixtures/mcp.yaml', $root . '/gateway.yaml');
        file_put_contents($root . '/gateway.yaml', <<<'YAML'

            tools:
              - prefix: pub
                name: issues
                description: Read issue summary.
                steps: [{id: fetch, tool: gh_list_issues}]
                output: '{fetch.result.0.text}'
            YAML, FILE_APPEND);
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', str_repeat('a', 40));
        try {
            $client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer ' . str_repeat('a', 40)]);
            $loader = new ConfigLoader(new YamlFiles($root, new ArrayAdapter()), 'gateway.yaml');
            self::getContainer()->set(ConfigLoader::class, $loader);
            self::getContainer()->set('asterism.upstream_client', (new Upstreams(new MockClock()))->client());
            ManualDiscovery::publish(self::getContainer(), 'git');
            $client->request(
                'POST',
                '/api/tools/pub_issues',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: '{}',
            );
            self::assertResponseIsSuccessful();
            $data = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['result' => 'Done', 'completed' => ['fetch'], 'skipped' => []], $data);
        } finally {
            unset($_SERVER['TEST_ALEX_HASH']);
            $files->remove($root);
        }
    }

    /** Both transports reuse a listing published after the first client request. */
    public function testLargeCatalog(): void
    {
        $client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer ' . str_repeat('a', 40)]);
        $client->disableReboot();
        $clock = new MockClock();
        $fixtures = new Upstreams($clock);
        $fixtures->largeCatalog = true;
        $http = $fixtures->client();
        $upstream = new McpUpstream($http);
        $files = new YamlFiles(__DIR__ . '/../Fixtures', new ArrayAdapter());
        $discovery = new Discovery(
            $upstream,
            new OpenApiUpstream($http),
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            $clock,
        );
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, 'mcp.yaml'));
        self::getContainer()->set(Discovery::class, $discovery);
        self::getContainer()->set(McpUpstream::class, $upstream);
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', str_repeat('a', 40));
        try {
            $client->jsonRequest('POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
            self::assertResponseIsSuccessful();
            self::assertCount(5, json_decode($client->getResponse()->getContent(), true)['result']['tools']);
            self::assertSame(0, $fixtures->requests);
            ManualDiscovery::publish(self::getContainer(), 'git');
            $client->jsonRequest('POST', '/api/list', ['service' => 'git', 'limit' => 3]);
            $page = json_decode($client->getResponse()->getContent(), true);
            self::assertSame(1001, $page['total']);
            self::assertCount(3, $page['items']);
            $count = $fixtures->requests;
            $client->jsonRequest('POST', '/mcp', [
                'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
                'params' => ['name' => 'list', 'arguments' => ['search' => 'item_1001']],
            ]);
            $result = json_decode($client->getResponse()->getContent(), true)['result']['structuredContent'];
            self::assertSame('gh_item_1001', $result['items'][0]['name']);
            self::assertSame($count, $fixtures->requests);
            $client->request(
                'POST',
                '/api/tools/gh_item_1001',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: '{}',
            );
            self::assertResponseIsSuccessful();
            self::assertSame('Done', json_decode($client->getResponse()->getContent(), true)['result'][0]['text']);
        } finally {
            unset($_SERVER['TEST_ALEX_HASH']);
        }
    }
}
