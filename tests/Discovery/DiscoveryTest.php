<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\Catalog;
use App\Catalog\Connection;
use App\Catalog\DiscoveryOptions;
use App\Catalog\Entry;
use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\YamlFiles;
use App\Credentials\CredentialPlan;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Gateway\ToolFailure;
use App\Tests\Fixtures\Upstreams;
use App\Version;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Test the SDK client against local protocol messages and simulated expiry. */
final class DiscoveryTest extends TestCase
{
    private MockClock $clock;
    private Upstreams $fixtures;
    private McpUpstream $remote;
    private Discovery $discovery;
    private Principal $alex;
    private Connection $git;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->fixtures = new Upstreams($this->clock);
        $http = $this->fixtures->client();
        $this->remote = new McpUpstream($http);
        $this->discovery = new Discovery(
            $this->remote,
            new OpenApiUpstream($http),
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            $this->clock,
        );
        $this->alex = new Principal('alex', 'alex', []);
        $this->git = $this->service(new DiscoveryOptions(1, false, []));
    }

    /** Fetch both pages, then forward the original tool name using a separate session. */
    public function testLazyDiscoveryAndCall(): void
    {
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', str_repeat('a', 40));
        try {
            $files = new YamlFiles(__DIR__ . '/../Fixtures', new ArrayAdapter());
            $config = (new ConfigLoader($files, 'mcp.yaml'))->load();
        } finally {
            unset($_SERVER['TEST_ALEX_HASH']);
        }
        $catalog = new Catalog($this->alex, $config, $this->discovery);
        self::assertSame('git', $catalog->page([])['items'][0]['id']);
        self::assertSame(0, $this->fixtures->requests);
        self::assertSame(2, $catalog->page(['service' => 'git'])['total']);
        self::assertSame('Asterism', $this->fixtures->clientName);
        self::assertSame(Version::current(), $this->fixtures->clientVersion);
        $entry = $catalog->lookup('gh_create_issue');
        self::assertSame('create_issue', $entry->operation->upstreamName);
        self::assertSame(Decision::Permit, $entry->access);
        self::assertSame('Done', $this->remote->execute($entry, new \stdClass())['result'][0]->text);
    }

    /** Distinguish an expired login from insufficient permission after a successful MCP handshake. */
    #[TestWith([401, 'credentials_rejected'])]
    #[TestWith([403, 'upstream_failure'])]
    public function testCallRefusal(int $status, string $reason): void
    {
        $service = new Connection(
            'git',
            'Git',
            'gh',
            $this->git->server,
            new Policy(),
            [],
            'synthetic-key',
            $this->git->discovery,
            auth: new CredentialPlan('bearer', [(object) ['type' => 'personal']])
        );
        $tool = $this->discovery->operations($service, $this->alex)['gh_create_issue'];
        $this->fixtures->callRejection = $status;
        $before = $this->fixtures->requests;
        try {
            $this->remote->execute(new Entry($service, $tool, Decision::Permit), new \stdClass());
            self::fail('MCP accepted a refused call.');
        } catch (ToolFailure $error) {
            self::assertTrue($error->accessDenied);
            self::assertSame($reason, $error->getMessage());
            self::assertSame(401 === $status ? 'credential_start' : null, $error->payload()['action'] ?? null);
        }
        self::assertSame(3, $this->fixtures->requests - $before);
    }

    /** Personal snapshots partition by caller and are refreshed at the configured interval. */
    public function testExpiryAndPartitioning(): void
    {
        $this->discovery->operations($this->git, $this->alex);
        $count = $this->fixtures->requests;
        self::assertGreaterThan(0, $count);
        $this->discovery->operations($this->git, $this->alex);
        self::assertSame($count, $this->fixtures->requests);
        $this->discovery->operations($this->git, new Principal('sam', 'sam', []));
        self::assertSame(2 * $count, $this->fixtures->requests);
        $this->clock->sleep(61);
        $this->discovery->operations($this->git, $this->alex);
        self::assertSame(3 * $count, $this->fixtures->requests);
    }

    /** An allowlist change must apply even when automatic refresh is disabled. */
    public function testManualRefreshAndPolicyChanges(): void
    {
        $shared = $this->service(new DiscoveryOptions(0, true, []));
        $this->discovery->operations($shared, $this->alex);
        $count = $this->fixtures->requests;
        $this->clock->sleep(10000);
        $restricted = $this->service(new DiscoveryOptions(0, true, ['list_*' => new Policy(held: true)]));
        $tools = $this->discovery->operations($restricted, new Principal('sam', 'sam', []));
        self::assertSame(['gh_list_issues'], array_keys($tools));
        self::assertTrue($tools['gh_list_issues']->policy->held);
        self::assertSame($count, $this->fixtures->requests);
        $this->discovery->operations($restricted, $this->alex, refresh: true);
        self::assertSame(2 * $count, $this->fixtures->requests);
    }

    /** Refuse a concurrent cold read, then permit a warm read during a refresh. */
    public function testRefreshLock(): void
    {
        $this->fixtures->onRequest = function () {
            $this->fixtures->onRequest = null;
            try {
                $this->discovery->operations($this->git, $this->alex);
                self::fail('Concurrent cold discovery succeeded.');
            } catch (ToolFailure $error) {
                self::assertSame('discovery_in_progress', $error->getMessage());
            }
        };
        $this->discovery->operations($this->git, $this->alex);
        $this->clock->sleep(61);
        $this->fixtures->onRequest = function () {
            $this->fixtures->onRequest = null;
            self::assertCount(2, $this->discovery->operations($this->git, $this->alex));
        };
        $this->discovery->operations($this->git, $this->alex);
    }

    /** A failed page never replaces the last complete listing or extends its grace period. */
    public function testPartialFailure(): void
    {
        $this->discovery->operations($this->git, $this->alex);
        $this->clock->sleep(61);
        $this->fixtures->failSecondPage = true;
        self::assertCount(2, $this->discovery->operations($this->git, $this->alex));
        $this->clock->sleep(300);
        $this->expectException(ToolFailure::class);
        $this->discovery->operations($this->git, $this->alex);
    }

    /** A refused refresh must discard the listing even inside the grace period. */
    public function testAuthorizationRefusal(): void
    {
        $http = $this->fixtures->client();
        $discovery = new Discovery(
            new McpUpstream($http),
            new OpenApiUpstream($http),
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            $this->clock
        );
        self::assertCount(2, $discovery->operations($this->git, $this->alex));
        $this->clock->sleep(61);
        $http->setResponseFactory(new MockResponse('', ['http_code' => 403]));
        try {
            $discovery->operations($this->git, $this->alex);
            self::fail('MCP used a stale catalog after a refusal.');
        } catch (ToolFailure) {
            self::assertSame([], $discovery->previous($this->git, $this->alex));
        }
    }

    /** Replacing a credential must never reuse the previous service's stale snapshot. */
    public function testRotation(): void
    {
        $this->discovery->operations($this->git, $this->alex);
        $new = new Connection(
            'git',
            'Git',
            'gh',
            $this->git->server,
            new Policy(),
            [],
            'replacement',
            $this->git->discovery,
        );
        $this->fixtures->failSecondPage = true;
        $this->expectException(ToolFailure::class);
        $this->discovery->operations($new, $this->alex);
    }

    /** Unmatched and forbidden names must not start discovery for a cold service. */
    public function testDeniedDirectLookupIsLocal(): void
    {
        $service = $this->service(new DiscoveryOptions(1, false, [
            'list_issues' => new Policy(),
            'create_issue' => new Policy(deny: ['blocked']),
        ]));
        $caller = new Principal('sam', 'sam', ['blocked']);
        $config = new GatewayConfig([], ['git' => $service], Decision::Permit, []);
        $catalog = new Catalog($caller, $config, $this->discovery);
        foreach (['gh_create_issue', 'gh_delete_issue'] as $name) {
            try {
                $catalog->lookup($name);
                self::fail('Forbidden direct lookup succeeded.');
            } catch (ToolFailure $error) {
                self::assertSame('unknown_tool', $error->getMessage());
            }
        }
        self::assertSame(0, $this->fixtures->requests);
    }

    /** Use a static service identity with the requested partition policy. */
    private function service(DiscoveryOptions $options): Connection
    {
        return new Connection('git', 'Git', 'gh', 'https://git.example.org/mcp', new Policy(), [], null, $options);
    }
}
