<?php

declare(strict_types=1);

namespace App\Tests\Assistant;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Assistant\Assistant;
use App\Assistant\ModelClient;
use App\Catalog\Catalog;
use App\Catalog\Connection;
use App\Catalog\DiscoveryOptions;
use App\Configuration\AssistantSettings;
use App\Configuration\GatewayConfig;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Tests\Fixtures\Upstreams;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Run discovery and model selection independently. A matching name is never an instruction to call it.
 *
 * @phpstan-import-type CatalogData from Assistant
 */
final class ShortlistTest extends TestCase
{
    private Upstreams $fixtures;
    private Discovery $discovery;
    private MockHttpClient $http;
    private Assistant $assistant;
    /** @var list<string> */
    private array $selection = [];
    /** @var list<array{role: string, content: string}> */
    private array $messages;
    /** @var CatalogData */
    private array $payload;

    protected function setUp(): void
    {
        $clock = new MockClock();
        $this->fixtures = new Upstreams($clock);
        $upstream = $this->fixtures->client();
        $this->discovery = new Discovery(
            new McpUpstream($upstream),
            new OpenApiUpstream($upstream),
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            $clock
        );
        $this->http = new MockHttpClient($this->reply(...));
        $this->assistant = new Assistant(new ModelClient($this->http));
    }

    /** With no limits configured, every contract precedes the question in a stable message prefix. */
    public function testFullCatalog(): void
    {
        $this->fixtures->largeCatalog = true;
        $first = 'Can I use gh_item_1?';
        $last = "Welche Felder braucht gh_item_1001?\nBitte mit Beispiel.";
        $this->selection = ['gh_item_1001'];
        $reply = $this->assistant->ask($this->catalog([], publish: true), $first);
        self::assertCount(1001, $this->payload['tools']);
        self::assertFalse($reply['partial']);
        self::assertFalse($this->payload['partial']);
        self::assertSame('gh_item_1001', $reply['recommendations'][0]['tool']);
        $names = array_map(static fn (int $id): string => 'gh_item_' . $id, range(1, 1001));
        self::assertEqualsCanonicalizing($names, array_column($this->payload['tools'], 'name'));
        self::assertSame(
            array_fill(0, 1001, ['type' => 'object']),
            array_column($this->payload['tools'], 'inputSchema')
        );
        self::assertSame(['system', 'user', 'user'], array_column($this->messages, 'role'));
        self::assertSame($first, $this->messages[2]['content']);
        $prefix = array_slice($this->messages, 0, 2);

        $this->assistant->ask($this->catalog([]), $last);
        self::assertSame($prefix, array_slice($this->messages, 0, 2));
        self::assertSame(['role' => 'user', 'content' => $last], $this->messages[2]);
    }

    /** Ranking finds an exact name near the end of 1,001 tools and rejects unsent but valid results. */
    public function testLongCatalog(): void
    {
        $this->fixtures->largeCatalog = true;
        $catalog = $this->catalog([], limit: 1, publish: true);
        $this->selection = ['gh_item_999'];
        $reply = $this->assistant->ask($catalog, 'Can I use GH_item_999?');
        self::assertTrue($reply['partial']);
        self::assertSame(['gh_item_999'], array_column($this->payload['tools'], 'name'));
        self::assertSame('permit', $reply['recommendations'][0]['access']);
        $requests = $this->fixtures->requests;
        $this->selection = ['gh_item_1'];
        $second = $this->assistant->ask($catalog, 'Can I use GH_item_999?');
        self::assertSame([], $second['recommendations']);
        self::assertSame('Example answer.', $second['answer']);
        self::assertSame(2, $this->http->getRequestsCount());
        self::assertSame($requests, $this->fixtures->requests);
    }

    /** A single discovery snapshot must not cache permission decisions, descriptions or model prompts. */
    public function testChangingPolicy(): void
    {
        $this->selection = ['gh_create_issue'];
        $permitted = $this->catalog(['*' => new Policy()], publish: true);
        $this->assistant->ask($permitted, 'create an issue');
        $requests = $this->fixtures->requests;
        $catalog = $this->catalog(['list_*' => new Policy(), 'create_*' => new Policy(Decision::Deny)], limit: 1);
        $result = $this->assistant->ask($catalog, 'Who can publish bug reports?');
        self::assertSame('deny', $result['recommendations'][0]['access']);
        self::assertSame('Publish bug reports', $this->payload['tools'][0]['description']);
        self::assertArrayNotHasKey('inputSchema', $this->payload['tools'][0]);
        self::assertSame(['gh_list_issues'], array_column($catalog->page(['search' => ''])['items'], 'name'));
        $this->selection = [];
        $hidden = $this->catalog(['list_*' => new Policy(), 'create_*' => new Policy(Decision::Hidden)]);
        $this->assistant->ask($hidden, 'Which tools are available?');
        self::assertSame(['gh_list_issues'], array_column($this->payload['tools'], 'name'));
        self::assertSame($requests, $this->fixtures->requests);
    }

    /** A fully restricted service can disclose an explicit denial without probing remote credentials. */
    public function testDeniedService(): void
    {
        $catalog = $this->catalog(
            ['create_issue' => new Policy(), 'list_issues' => new Policy(Decision::Hidden)],
            service: new Policy(permit: ['maintainers'])
        );
        self::assertSame([], $catalog->services);
        $this->selection = ['gh_create_issue'];
        $answer = $this->assistant->ask($catalog, 'Publish a bug report');
        self::assertSame('deny', $answer['recommendations'][0]['access']);
        self::assertSame(['gh_create_issue'], array_column($this->payload['tools'], 'name'));
        self::assertSame(0, $this->fixtures->requests);
    }

    /** A hidden service and a missing selector never expose a configured summary. */
    public function testHiddenAndAbsent(): void
    {
        foreach (
            [
                $this->catalog(['create_issue' => new Policy()], service: new Policy(Decision::Hidden)),
                $this->catalog(['other' => new Policy(Decision::Deny)])
            ] as $catalog
        ) {
            $this->assistant->ask($catalog, 'Publish a bug report');
            self::assertSame([], $this->payload['tools']);
        }
        self::assertSame(0, $this->fixtures->requests);
    }

    /** A failed upstream yields incomplete advice without forwarding server or credential errors. */
    public function testDiscoveryFailure(): void
    {
        $this->fixtures->failSecondPage = true;
        $result = $this->assistant->ask($this->catalog([]), 'Read issues');
        self::assertTrue($result['partial']);
        self::assertTrue($this->payload['partial']);
        self::assertSame([], $this->payload['tools']);
        self::assertStringNotContainsString('example.org', serialize($this->payload));
    }

    /**
     * Use the same connection and principal across changes to local disclosure rules.
     *
     * @param array<string, Policy> $selectors
     */
    private function catalog(
        array $selectors,
        ?int $limit = null,
        Policy $service = new Policy(),
        bool $publish = false,
    ): Catalog {
        $settings = new AssistantSettings(
            'https://model.example.org/ask',
            'fixture',
            deniedSummaries: ['gh_create_issue' => 'Publish bug reports', 'gh_list_issues' => 'Browse reports'],
            maxCandidates: $limit
        );
        $git = new Connection(
            'git',
            'Git',
            'gh',
            'https://git.example.org/mcp',
            $service,
            [],
            null,
            new DiscoveryOptions(0, false, $selectors)
        );
        $config = new GatewayConfig([], ['git' => $git], Decision::Permit, [], assistant: $settings);

        $caller = new Principal('test', 'Test', []);
        if ($publish) {
            $this->discovery->operations($git, $caller, refresh: true);
        }

        return new Catalog($caller, $config, $this->discovery);
    }

    /**
     * Capture exactly the data available to a model making a selection.
     *
     * @param array{body: string, ...} $options
     */
    private function reply(string $method, string $url, array $options): JsonMockResponse
    {
        $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
        $this->messages = $body['messages'];
        $this->payload = json_decode($this->messages[1]['content'], true, flags: JSON_THROW_ON_ERROR);
        $content = json_encode(
            ['answer' => 'Example answer.', 'recommendations' => $this->selection],
            JSON_THROW_ON_ERROR
        );

        return new JsonMockResponse(['choices' => [[
            'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $content],
        ]]]);
    }
}
