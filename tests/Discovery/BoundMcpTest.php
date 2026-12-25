<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Assistant\Assistant;
use App\Assistant\ModelClient;
use App\Assistant\ToolContext;
use App\Catalog\Catalog;
use App\Catalog\Connection;
use App\Catalog\DiscoveryOptions;
use App\Configuration\GatewayConfig;
use App\Discovery\CatalogSlot;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Gateway\Activity;
use App\Gateway\Gateway;
use App\Gateway\HttpExecutor;
use App\Gateway\ToolFailure;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Exercise real MCP client serialization and cache replacement with synthetic SDK messages. */
final class BoundMcpTest extends TestCase
{
    private ArrayAdapter $cache;
    private LockFactory $locks;
    private Principal $caller;
    private MockHttpClient $http;
    private McpUpstream $remote;
    private Discovery $discovery;

    /** Keep this service's listing until a successful manual refresh. */
    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->caller = new Principal('alex', 'alex', []);
        $this->http = new MockHttpClient();
        $this->remote = new McpUpstream($this->http);
        $this->discovery = new Discovery(
            $this->remote,
            new OpenApiUpstream($this->http),
            $this->cache,
            $this->locks,
            new MockClock(),
        );
    }

    /** Exercise the same remote method with a restricted direct selector and an alias-only selector. */
    private function service(bool $alias): Connection
    {
        $name = $alias
            ? ['name' => 'search', 'alias_of' => 'find', 'description' => 'Public search']
            : ['name' => 'find'];
        $options = DiscoveryOptions::fromConfig((object) ['tools' => [(object) ($name + [
            'fixed' => (object) ['scope' => 'fixed-value'], 'expose' => ['/query'],
        ])], 'discovery' => (object) ['interval' => 0]]);

        return new Connection(
            'db',
            'Search',
            'db',
            'https://db.example.org/mcp',
            new Policy(),
            [],
            null,
            $options
        );
    }

    /** The caller and assistant see only the approved query. The MCP client receives the complete request. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testMcpArguments(bool $alias): void
    {
        $name = $alias ? 'db_search' : 'db_find';
        $call = new JsonMockResponse(['jsonrpc' => '2.0', 'id' => 2, 'result' => [
            'content' => [['type' => 'text', 'text' => 'OK']],
        ]]);
        $this->http->setResponseFactory([...$this->handshake(), $this->listing(), ...$this->handshake(), $call]);
        $config = new GatewayConfig([], ['db' => $this->service($alias)], Decision::Permit, []);
        $this->discovery->operations($config->connections['db'], $this->caller, refresh: true);
        $catalog = new Catalog($this->caller, $config, $this->discovery);
        $context = ToolContext::contract($catalog->lookup($name));
        self::assertSame($name, $context['name']);
        self::assertSame($alias ? 'Public search' : 'find', $context['description']);
        self::assertSame(['query'], array_keys((array) $context['inputSchema']['properties']));
        self::assertStringNotContainsString('fixed-value', json_encode($context, JSON_THROW_ON_ERROR));
        $gateway = new Gateway(
            new HttpExecutor($this->http),
            new Activity($this->cache, new MockClock(), $this->locks, new NullLogger()),
            $this->remote,
            new Assistant(new ModelClient($this->http)),
        );
        $gateway->run($catalog, 'call', ['tool' => $name, 'arguments' => (object) ['query' => 'demo']]);
        $request = json_decode($call->getRequestOptions()['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('find', $request['params']['name']);
        self::assertEquals(['query' => 'demo', 'scope' => 'fixed-value'], $request['params']['arguments']);
        self::assertSame('tools/call', $request['method']);
    }

    /** An incompatible change must fail before publication, including under a personal cache key. */
    #[TestWith([false, 'find', 'invalid_argument_binding'])]
    #[TestWith([true, 'find', 'invalid_argument_binding'])]
    #[TestWith([true, 'search', 'ambiguous_tool_selection'])]
    public function testInvalidRefresh(bool $alias, string $nextName, string $reason): void
    {
        $service = $this->service($alias);
        $this->http->setResponseFactory([
            ...$this->handshake(), $this->listing(), ...$this->handshake(), $this->listing('integer', $nextName),
        ]);
        $this->discovery->operations($service, $this->caller, refresh: true);
        $key = (new CatalogSlot($service, $this->caller))->key;
        $before = $this->cache->getItem($key)->get();
        self::assertStringNotContainsString('fixed-value', serialize($before));
        try {
            $this->discovery->operations($service, $this->caller, refresh: true);
            self::fail('Incompatible listing published.');
        } catch (ToolFailure $error) {
            self::assertSame($reason, $error->getMessage());
        }
        self::assertEquals($before, $this->cache->getItem($key)->get());
        $this->http->setResponseFactory(static fn () => self::fail('A warm lookup contacted the upstream.'));
        self::assertCount(1, $this->discovery->operations($service, $this->caller));
    }

    /** @return list<MockResponse> Reply to the handshake and acknowledge its notification. */
    private function handshake(): array
    {
        return [
            new JsonMockResponse(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
                'protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => 'fixture', 'version' => '1'],
            ]]),
            new MockResponse('', ['http_code' => 202]),
        ];
    }

    /** Simulate a changed upstream constraint or a new operation colliding with an alias. */
    private function listing(string $type = 'string', string $name = 'find'): MockResponse
    {
        return new JsonMockResponse(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['tools' => [[
            'name' => $name, 'inputSchema' => [
                'type' => 'object', 'required' => ['scope', 'query'],
                'properties' => ['scope' => ['type' => $type], 'query' => ['type' => 'string']],
            ],
        ]]]]);
    }
}
