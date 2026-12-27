<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Tests\Fixtures\TemporaryDirectory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Share one raw OpenAPI listing while resolving two callers' aliases across MCP, HTTP and the assistant. */
final class AliasTransportTest extends WebTestCase
{
    private const CONFIG = <<<'YAML'
        settings:
          config: {permit: [daily]}
          assistant:
            enabled: true
            endpoint: https://model.example.org/v1/chat/completions
            model: example
            denied_summaries: {tr_weekly: Weekly schedule, tr_hidden: Secret}
        users:
          - {id: alex, username: alex, groups: [daily], token_hash: '%env(TEST_DAILY_HASH)%'}
          - {id: sam, username: sam, groups: [weekly], token_hash: '%env(TEST_WEEKLY_HASH)%'}
        connections:
          - id: tracker
            prefix: tr
            name: Tracker
            type: openapi
            server: https://tracker.example.org/v1
            specs: issues.yaml
            discovery: {interval: 0, scope: shared}
            tools:
              - name: daily
                alias_of: create_issue
                description: Daily review
                permit: [daily]
                fixed: {project: internal, body: {title: Standup}}
                expose: [/body/labels]
              - name: weekly
                alias_of: create_issue
                description: Weekly review
                permit: [weekly]
                fixed: {project: external}
                expose: [/body/title]
              - {name: hidden, alias_of: create_issue, description: Internal, policy: hidden}
        YAML;

    private string $directory;
    private KernelBrowser $client;
    private MockHttpClient $http;
    private string $sam;

    /** Use a local contract and synthetic identities. All remote requests are intercepted. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path('asterism-alias-');
        $files = new Filesystem();
        $files->copy(__DIR__ . '/../../docs/examples/issues.yaml', $this->directory . '/issues.yaml');
        $files->dumpFile($this->directory . '/gateway.yaml', self::CONFIG);
        $alex = bin2hex(random_bytes(20));
        $this->sam = bin2hex(random_bytes(20));
        $_SERVER['TEST_DAILY_HASH'] = hash('sha256', $alex);
        $_SERVER['TEST_WEEKLY_HASH'] = hash('sha256', $this->sam);
        $this->client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer ' . $alex]);
        $this->client->disableReboot();
        $loader = new ConfigLoader(new YamlFiles($this->directory, new ArrayAdapter()), 'gateway.yaml');
        self::getContainer()->set(ConfigLoader::class, $loader);
        self::getContainer()->set('cache.app', new ArrayAdapter());
        self::getContainer()->set('asterism.upstream_client', $this->http = new MockHttpClient());
        ManualDiscovery::publish(self::getContainer(), 'tracker');
    }

    /** Discard the temporary fixture. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_DAILY_HASH'], $_SERVER['TEST_WEEKLY_HASH']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** A shared snapshot must never reuse the previous caller's view, schema or binding. */
    public function testTwoAliases(): void
    {
        $this->checkContract('tr_daily', 'Daily review', 'labels');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $this->sam);
        $this->checkContract('tr_weekly', 'Weekly review', 'title');
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** Both transports expose only the approved public fields. Direct raw calls cannot bypass selectors. */
    private function checkContract(string $name, string $description, string $input): void
    {
        $items = $this->mcp('list', ['service' => 'tracker'])['items'];
        self::assertSame([$name], array_column($items, 'name'));
        $help = $this->mcp('help', ['tool' => $name]);
        $this->client->request('GET', '/openapi.json');
        self::assertResponseIsSuccessful();
        $paths = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['paths'];
        $path = $paths['/api/tools/' . $name]['post'];
        self::assertSame($description, $help['description']);
        self::assertSame($description, $path['description']);
        $schema = $path['requestBody']['content']['application/json']['schema'];
        self::assertSame($schema, $help['inputSchema']);
        self::assertSame([$input], array_keys($schema['properties']['body']['properties']));
        $other = 'tr_daily' === $name ? 'tr_weekly' : 'tr_daily';
        foreach (['tr_create_issue', $other, 'tr_hidden'] as $forbidden) {
            self::assertArrayNotHasKey('/api/tools/' . $forbidden, $paths);
            $result = $this->mcp('call', ['tool' => $forbidden, 'arguments' => new \stdClass()]);
            self::assertSame('unknown_tool', $result['error']);
            $this->client->jsonRequest('POST', '/api/tools/' . $forbidden, ['body' => ['title' => 'Attempt']]);
            self::assertResponseStatusCodeSame(404);
        }
    }

    /** Each alias submits its own complete request to the same underlying operation. */
    public function testInvocation(): void
    {
        $daily = new JsonMockResponse(['id' => 1]);
        $weekly = new JsonMockResponse(['id' => 2]);
        $this->http->setResponseFactory([$daily, $weekly]);
        $override = $this->mcp('call', ['tool' => 'tr_daily', 'arguments' => ['project' => 'other']]);
        self::assertSame('invalid_arguments', $override['error']);
        $result = $this->mcp('call', ['tool' => 'tr_daily', 'arguments' => new \stdClass()]);
        self::assertSame(['id' => 1], $result['result']);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $this->sam);
        $this->client->jsonRequest('POST', '/api/tools/tr_weekly', ['body' => ['title' => 'Check-in']]);
        self::assertResponseIsSuccessful();
        self::assertSame('https://tracker.example.org/v1/projects/internal/issues', $daily->getRequestUrl());
        self::assertSame('https://tracker.example.org/v1/projects/external/issues', $weekly->getRequestUrl());
        self::assertJsonStringEqualsJsonString('{"title":"Standup"}', $daily->getRequestOptions()['body']);
        self::assertJsonStringEqualsJsonString('{"title":"Check-in"}', $weekly->getRequestOptions()['body']);
        self::assertSame(2, $this->http->getRequestsCount());
    }

    /** Allow an approved denial notice while withholding fixed values, hidden names and the raw method. */
    public function testAssistant(): void
    {
        $reply = new JsonMockResponse(['choices' => [[
            'message' => ['role' => 'assistant', 'content' => 'Use daily reviews.'], 'finish_reason' => 'stop',
        ]]]);
        $inventory = $this->mcp('config', ['action' => 'inventory', 'service' => 'tracker']);
        self::assertContains('tr_hidden', array_column($inventory['items'], 'qualified'));
        $this->http->setResponseFactory($reply);
        $this->mcp('ask', ['question' => 'Which reviews can I run?']);
        $body = $reply->getRequestOptions()['body'];
        $prompt = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['messages'][1]['content'];
        $tools = array_column(json_decode($prompt, true, flags: JSON_THROW_ON_ERROR)['tools'], null, 'name');
        self::assertArrayNotHasKey('config', $tools);
        self::assertSame('deny', $tools['tr_weekly']['access']);
        self::assertSame('Weekly schedule', $tools['tr_weekly']['description']);
        self::assertArrayNotHasKey('inputSchema', $tools['tr_weekly']);
        self::assertSame('Daily review', $tools['tr_daily']['description']);
        $inputs = $tools['tr_daily']['inputSchema']['properties']['body']['properties'];
        self::assertSame(['labels'], array_keys($inputs));
        foreach (['create_issue', 'tr_hidden', 'Standup', 'Weekly review'] as $private) {
            self::assertStringNotContainsString($private, $prompt);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed> Structured MCP result or controlled error.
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
