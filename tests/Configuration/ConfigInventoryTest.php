<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\Catalog;
use App\Catalog\Connection;
use App\Catalog\DiscoveryOptions;
use App\Catalog\OpenApiSource;
use App\Catalog\Operation;
use App\Configuration\ConfigInventory;
use App\Configuration\GatewayConfig;
use App\Credentials\CredentialPlan;
use App\Credentials\PersonalTokens;
use App\Credentials\Resolver;
use App\Credentials\TokenExchange;
use App\Discovery\CatalogSlot;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Gateway\ToolFailure;
use App\Identity\ProviderHttp;
use App\Storage\Vault;
use App\Tests\Fixtures\Upstreams;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** The inventory is separate from the caller's ordinary catalog, including on hidden services. */
final class ConfigInventoryTest extends TestCase
{
    private Principal $caller;
    private Resolver $resolver;
    private Upstreams $upstreams;
    private ArrayAdapter $cache;
    private Discovery $discovery;

    /** Only the caller's synthetic credential may be used for remote discovery. */
    protected function setUp(): void
    {
        $clock = new MockClock();
        $this->caller = new Principal('op', 'operator', ['authors'], claims: ['git' => 'private-token']);
        $this->resolver = new Resolver(
            new PersonalTokens(new Vault(__DIR__, null), $clock),
            new TokenExchange(new ProviderHttp())
        );
        $this->upstreams = new Upstreams($clock);
        $http = $this->upstreams->client();
        $this->cache = new ArrayAdapter();
        $this->discovery = new Discovery(
            new McpUpstream($http),
            new OpenApiUpstream($http),
            $this->cache,
            new LockFactory(new InMemoryStore()),
            $clock
        );
    }

    /** The inventory reads a manually published listing without granting execution rights. */
    public function testHiddenInventory(): void
    {
        $options = new DiscoveryOptions(0, false, ['create_issue' => new Policy(), 'gone' => new Policy()]);
        $service = new Connection(
            'git',
            'Git',
            'gh',
            'https://git.example.org/mcp',
            new Policy(Decision::Hidden),
            [],
            null,
            $options,
            auth: new CredentialPlan('bearer', [(object) ['type' => 'claim', 'claim' => 'git']])
        );
        $config = new GatewayConfig([], ['git' => $service], Decision::Deny, []);
        $catalog = new Catalog($this->caller, $config, $this->discovery, $this->resolver);
        self::assertSame([], $catalog->services);
        $page = ConfigInventory::page($config, $catalog, $this->discovery, ['detail' => 'full']);
        self::assertFalse($page['items'][0]['visible']);
        self::assertSame('hidden', $page['items'][0]['rules']['policy']);
        self::assertSame(0, $this->upstreams->requests);
        $this->upstreams->onRequest = static function (array $options): void {
            self::assertContains('Authorization: Bearer private-token', $options['headers']);
        };
        $resolved = $this->resolver->resolve($service, $this->caller, $config->security);
        $this->discovery->operations($resolved, $this->caller, refresh: true);
        $requests = $this->upstreams->requests;
        $inventory = ConfigInventory::page($config, $catalog, $this->discovery, ['service' => 'git']);
        self::assertSame(['create_issue', 'list_issues', 'gone'], array_column($inventory['items'], 'name'));
        self::assertSame(['hidden', 'unselected', 'missing'], array_column($inventory['items'], 'access'));
        self::assertStringNotContainsString('private-token', serialize($inventory));
        self::assertArrayNotHasKey('inputSchema', $inventory['items'][0]);
        self::assertSame($requests, $this->upstreams->requests);
        self::assertTrue($this->cache->hasItem((new CatalogSlot($service, $this->caller))->key));
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('unknown_tool');
        $catalog->lookup('gh_create_issue');
    }

    /** Request mappings and fixed argument values stay private. Show contracts for authoring new aliases. */
    #[TestWith(['hold'])]
    #[TestWith(['confirm'])]
    public function testLocalSpecification(string $state): void
    {
        $spec = new OpenApiSource('sample.yaml', <<<'YAML'
            openapi: 3.0.3
            info: {title: Test, version: '1'}
            paths:
              /private-route:
                get:
                  operationId: find
                  summary: Search
                  responses: {200: {description: OK}}
                  parameters:
                    - {in: query, name: project, required: true, schema: {type: string}}
                    - {in: query, name: query, schema: {type: string}}
                trace:
                  operationId: trace_call
            YAML);
        $options = DiscoveryOptions::fromConfig((object) ['tools' => [(object) [
            'name' => 'find', 'deny' => ['guests'],
        ], (object) [
            'name' => 'reports', 'description' => 'Search reports', 'alias_of' => 'find',
            'fixed' => (object) ['project' => 'private-project'], 'expose' => ['/query'],
            'permit' => ['authors'], 'state' => $state,
        ]]]);
        $service = new Connection(
            'search',
            'Search',
            'db',
            'https://example.org',
            new Policy(),
            [],
            null,
            $options,
            $spec
        );
        $config = new GatewayConfig([], ['search' => $service], Decision::Permit, []);
        $catalog = new Catalog($this->caller, $config, $this->discovery);
        $this->discovery->operations($service, $this->caller, refresh: true);
        $items = ConfigInventory::page($config, $catalog, $this->discovery, [
            'service' => 'search', 'detail' => 'full',
        ])['items'];
        $rows = array_column($items, null, 'name');
        self::assertSame('unsupported', $rows['trace_call']['access']);
        self::assertArrayHasKey('reason', $rows['trace_call']);
        self::assertSame(['guests'], $rows['find']['rules']['deny']);
        self::assertSame(['project', 'query'], array_keys((array) $rows['find']['inputSchema']['properties']));
        self::assertSame('find', $rows['reports']['alias_of']);
        self::assertSame('db_reports', $rows['reports']['qualified']);
        self::assertSame('Search reports', $rows['reports']['description']);
        self::assertSame($state, $rows['reports']['access']);
        self::assertSame($state, $rows['reports']['rules']['state']);
        self::assertSame(['authors'], $rows['reports']['rules']['permit']);
        self::assertSame(['/query'], $rows['reports']['expose']);
        self::assertSame(['query'], array_keys((array) $rows['reports']['inputSchema']['properties']));
        self::assertStringNotContainsString('private-', serialize($rows));
        self::assertSame(0, $this->upstreams->requests);
    }

    /** Filtering and pagination include every matching operation and exclude connection secrets. */
    public function testLocalTools(): void
    {
        $tools = [];
        foreach (Decision::cases() as $access) {
            $name = $access->value;
            $rule = new Policy($access);
            $tools['a_' . $name] = new Operation('a_' . $name, 'Item', ['type' => 'object'], $rule, $name);
        }
        $service = new Connection('local', 'Local', 'a', 'https://example.org', new Policy(), $tools, 'private-token');
        $config = new GatewayConfig([], ['local' => $service], Decision::Deny, []);
        $catalog = new Catalog($this->caller, $config, $this->discovery);
        $page = ConfigInventory::page($config, $catalog, $this->discovery, [
            'service' => 'local', 'detail' => 'full', 'search' => 'iTeM', 'limit' => 1, 'offset' => 3,
        ]);
        self::assertSame(5, $page['total']);
        self::assertSame('deny', $page['policy']);
        self::assertSame(['deny'], array_column($page['items'], 'access'));
        self::assertStringNotContainsString('private-token', serialize($page));
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('unknown_service');
        ConfigInventory::page($config, $catalog, $this->discovery, ['service' => 'unknown']);
    }
}
