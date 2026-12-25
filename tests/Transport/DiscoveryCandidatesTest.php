<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Assistant\ModelClient;
use App\Command\DiscoverCommand;
use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Discovery\Discovery;
use App\Tests\Fixtures\Upstreams;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Yaml\Yaml;

/** Review an upstream candidate and approve it without restarting the gateway. */
final class DiscoveryCandidatesTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $directory;
    /** @var list<string> */
    private array $sentTools = [];
    private string $reviewer;
    private string $reader;

    /** Configure an isolated profile and intercept both upstream and model requests. */
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/asterism-' . bin2hex(random_bytes(6));
        $this->configure(false);
        $this->reviewer = bin2hex(random_bytes(20));
        $this->reader = bin2hex(random_bytes(20));
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', $this->reviewer);
        $_SERVER['TEST_READER_HASH'] = hash('sha256', $this->reader);
        $this->client = self::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2))]);
        $this->client->disableReboot();
    }

    /** Remove the temporary profile and synthetic verifier. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH'], $_SERVER['TEST_READER_HASH']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** Replacing just the selectors exercises approval and rollback on a warm gateway. */
    private function configure(bool $approved): void
    {
        $profile = Yaml::parseFile(__DIR__ . '/../Fixtures/mcp.yaml');
        $profile['settings']['assistant'] = [
            'enabled' => true, 'endpoint' => 'https://model.example.org/v1/chat/completions', 'model' => 'example',
        ];
        $profile['users'][0]['groups'] = ['editors'];
        $profile['users'][] = ['id' => 'reader', 'username' => 'reader', 'token_hash' => '%env(TEST_READER_HASH)%'];
        $profile['connections'][0]['tools'] = [['match' => 'list_*']];
        if ($approved) {
            $profile['connections'][0]['tools'][] = ['name' => 'create_issue', 'permit' => ['editors']];
        }
        (new Filesystem())->dumpFile($this->directory . '/mcp.yaml', Yaml::dump($profile, 8, 2));
    }

    /** The CLI and both transports use the same local principal, loader and discovery cache. */
    private function review(Upstreams $upstream): void
    {
        $loader = new ConfigLoader(new YamlFiles($this->directory, new ArrayAdapter()), 'mcp.yaml');
        $container = self::getContainer();
        $container->set(ConfigLoader::class, $loader);
        // The kernel resets the container's in-memory cache between HTTP requests.
        $container->set('cache.app', new FilesystemAdapter(directory: $this->directory . '/cache'));
        $container->set('asterism.upstream_client', $this->growingCatalog($upstream));
        $container->set(ModelClient::class, new ModelClient(new MockHttpClient($this->model(...))));
        $discovery = $container->get(Discovery::class);
        $command = new CommandTester(new DiscoverCommand($loader, $discovery));
        $config = $loader->load();
        foreach ([[], [['name' => 'create_issue']]] as $expected) {
            $result = $command->run(['service' => 'git', '--user' => 'alex', '--candidates' => true]);
            self::assertSame(0, $result->statusCode, $result->getOutput());
            self::assertSame(['candidates' => $expected, 'unsupported' => []], Yaml::parse($result->getOutput()));
            self::assertSame([], $discovery->previous($config->connections['git'], $config->principal('alex')));
        }
    }

    /** The second page with create_issue appears only after the first candidate review. */
    private function growingCatalog(Upstreams $upstream): MockHttpClient
    {
        $http = $upstream->client();
        $initial = true;

        return new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (
            $http,
            &$initial,
        ): MockResponse {
            $response = $http->request($method, $url, ['body' => $options['body']]);
            if (202 === $response->getStatusCode()) {
                return new MockResponse('', ['http_code' => 202]);
            }
            $data = $response->toArray();
            if ($initial && isset($data['result']['nextCursor'])) {
                unset($data['result']['nextCursor']);
                $initial = false;
            }

            return new JsonMockResponse($data);
        });
    }

    /** Approval and rollback change the catalogs and call permissions on the next request. */
    public function testExplicitApproval(): void
    {
        $upstream = new Upstreams(new MockClock());
        $this->review($upstream);
        ManualDiscovery::publish(self::getContainer(), 'git');
        ManualDiscovery::publish(self::getContainer(), 'git', 'reader');
        $this->assertReadOnly($this->reviewer, $upstream);
        $this->assertReadOnly($this->reader, $upstream);
        $warmed = $upstream->requests;

        $this->configure(true);
        $this->assertReadOnly($this->reader, $upstream);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $this->reviewer);
        $this->assertCatalog(['gh_list_issues', 'gh_create_issue']);
        self::assertSame($warmed, $upstream->requests);
        $created = $this->mcp('call', ['tool' => 'gh_create_issue', 'arguments' => (object) []]);
        self::assertSame('Done', $created['result'][0]['text']);
        $this->postIssue();
        self::assertResponseIsSuccessful();
        self::assertSame($created, json_decode($this->client->getResponse()->getContent(), true));

        $requests = $upstream->requests;
        $this->configure(false);
        $this->assertReadOnly($this->reviewer, $upstream);
        $this->assertReadOnly($this->reader, $upstream);
        self::assertSame($requests, $upstream->requests);
    }

    /** Both transports reject a guessed name locally, even with a warm upstream catalog. */
    private function assertReadOnly(string $key, Upstreams $upstream): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $key);
        $this->assertCatalog(['gh_list_issues']);
        $requests = $upstream->requests;
        $call = ['tool' => 'gh_create_issue', 'arguments' => (object) []];
        self::assertSame('unknown_tool', $this->mcp('call', $call)['error']);
        $this->postIssue();
        self::assertResponseStatusCodeSame(404);
        self::assertSame($requests, $upstream->requests);
    }

    /**
     * Inspect the catalog actually sent to the model, independent of the model's answer.
     *
     * @param array{body: string, ...} $options
     */
    private function model(string $method, string $url, array $options): JsonMockResponse
    {
        self::assertSame('POST', $method);
        self::assertSame('https://model.example.org/v1/chat/completions', $url);
        $request = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
        $context = json_decode($request['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
        $this->sentTools = array_column($context['tools'], 'name');

        return new JsonMockResponse(['choices' => [[
            'message' => ['role' => 'assistant', 'content' => 'Check the issue tools.'], 'finish_reason' => 'stop',
        ]]]);
    }

    /**
     * Compare the MCP list, the OpenAPI actions and the assistant's catalog.
     *
     * @param list<string> $expected
     */
    private function assertCatalog(array $expected): void
    {
        self::assertEqualsCanonicalizing(
            $expected,
            array_column($this->mcp('list', ['service' => 'git'])['items'], 'name'),
        );
        $this->client->request('GET', '/openapi.json');
        self::assertResponseIsSuccessful();
        $spec = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $paths = array_values(preg_grep('~^/api/tools/~', array_keys($spec['paths'])));
        self::assertEqualsCanonicalizing(array_map(static fn ($name) => '/api/tools/' . $name, $expected), $paths);
        $this->sentTools = [];
        $this->mcp('ask', ['question' => 'Which issue tools are available?']);
        self::assertEqualsCanonicalizing($expected, $this->sentTools);
    }

    /**
     * An MCP caller can only reach the candidate through the gateway tools.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function mcp(string $name, array $arguments): array
    {
        $this->client->jsonRequest('POST', '/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ]);
        self::assertResponseIsSuccessful();

        return json_decode(
            $this->client->getResponse()->getContent(),
            true,
            flags: JSON_THROW_ON_ERROR,
        )['result']['structuredContent'];
    }

    /** Send an empty JSON object to the direct HTTP action. */
    private function postIssue(): void
    {
        $this->client->request(
            'POST',
            '/api/tools/gh_create_issue',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{}',
        );
    }
}
