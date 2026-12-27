<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Tests\Fixtures\TemporaryDirectory;
use App\Tests\Fixtures\Upstreams;
use cebe\openapi\Reader;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/** Compare private OpenAPI views with MCP discovery over the same 1,001 upstream tools. */
final class CompactOpenApiTest extends WebTestCase
{
    private const COMPACT = '/openapi.json?mode=compact';
    private KernelBrowser $client;
    private Upstreams $upstream;
    private string $directory;

    /** Isolate credentials, catalog cache and HTTP requests from the deployed profile. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $key = bin2hex(random_bytes(20));
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', $key);
        $this->client = self::createClient([], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $key,
            'REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2)),
        ]);
        $this->client->disableReboot();
        $this->upstream = new Upstreams(new MockClock());
        $this->upstream->largeCatalog = true;
        $files = new YamlFiles($this->directory, new ArrayAdapter());
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, 'gateway.yaml'));
        self::getContainer()->set('cache.app', new ArrayAdapter());
        self::getContainer()->set('asterism.upstream_client', $this->upstream->client());
    }

    /** Release the temporary profile and synthetic verifier. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** Compact discovery stays local. A later full import keeps the same published contracts. */
    public function testLargeCatalog(): void
    {
        $this->configure(true);
        $compact = $this->document(self::COMPACT);
        $names = array_column(array_column($compact['paths'], 'post'), 'operationId');
        self::assertEqualsCanonicalizing(['status', 'list', 'help', 'call', 'user', 'ask', 'pub_summary'], $names);
        self::assertEqualsCanonicalizing($this->mcpNames(), $names);
        self::assertSame([], $compact['x-held-tools']);
        self::assertSame([], $compact['x-unavailable']);
        self::assertSame(0, $this->upstream->requests);

        ManualDiscovery::publish(self::getContainer(), 'git');
        $full = $this->document('/openapi.json');
        self::assertCount(1001 + count($names), $full['paths']);
        self::assertArrayHasKey('/api/tools/gh_item_1001', $full['paths']);
        self::assertSame(['pub_pending'], array_column($full['x-held-tools'], 'name'));
        foreach ($compact['paths'] as $path => $contract) {
            self::assertSame($contract, $full['paths'][$path]);
        }
        self::assertSame($compact, $this->document(self::COMPACT));

        $this->client->jsonRequest('POST', '/api/call', ['tool' => 'gh_item_1001', 'arguments' => (object) []]);
        self::assertResponseIsSuccessful();
        self::assertSame('Done', $this->json()['result'][0]['text']);
    }

    /** Changing permission and disabling the assistant affects the next request in both modes. */
    public function testRevocation(): void
    {
        $this->configure(true);
        self::assertArrayHasKey('/api/tools/pub_summary', $this->document(self::COMPACT)['paths']);
        $this->configure(false);
        $compact = $this->document(self::COMPACT);
        $names = array_column(array_column($compact['paths'], 'post'), 'operationId');
        self::assertEqualsCanonicalizing(['status', 'list', 'help', 'call', 'user'], $names);
        self::assertEqualsCanonicalizing($this->mcpNames(), $names);
        self::assertSame(0, $this->upstream->requests);
        ManualDiscovery::publish(self::getContainer(), 'git');
        $full = $this->document('/openapi.json?mode=full');
        self::assertCount(1006, $full['paths']);
        self::assertArrayNotHasKey('/api/tools/pub_summary', $full['paths']);
        $this->client->request(
            'POST',
            '/api/tools/pub_summary',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{}',
        );
        self::assertResponseStatusCodeSame(404);
    }

    /** A malformed mode must never trigger an unexpected full catalog refresh. */
    #[TestWith(['mode=unknown'])]
    #[TestWith(['mode='])]
    #[TestWith(['mode[]=compact'])]
    public function testInvalidMode(string $query): void
    {
        $this->configure(false);
        $this->client->request('GET', '/openapi.json?' . $query);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(['error' => 'invalid_openapi_mode'], $this->json());
        self::assertSame(0, $this->upstream->requests);
    }

    /** The compact document uses the same bearer challenge as the full document. */
    public function testAuthentication(): void
    {
        $this->configure(false);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->client->request('GET', self::COMPACT);
        self::assertResponseStatusCodeSame(401);
        self::assertSame(0, $this->upstream->requests);
    }

    /**
     * Validate each document with a separate OpenAPI parser.
     *
     * @return array{
     *     paths: array<string, array<string, mixed>>,
     *     'x-held-tools': list<array{name: string, ...}>,
     *     'x-unavailable': array<string, string>,
     *     ...
     * }
     */
    private function document(string $url): array
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue(Reader::readFromJson($response->getContent())->validate());

        return $this->json();
    }

    /**
     * Request the SDK's public tool list for the same caller.
     *
     * @return list<string>
     */
    private function mcpNames(): array
    {
        $this->client->jsonRequest('POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertResponseIsSuccessful();

        return array_column($this->json()['result']['tools'], 'name');
    }

    /**
     * Decode the most recent response strictly.
     *
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Keep the backing remote tool the same for permitted, held, denied and hidden root workflows. */
    private function configure(bool $editor): void
    {
        $profile = Yaml::parseFile(__DIR__ . '/../Fixtures/mcp.yaml');
        if ($editor) {
            $profile['users'][0]['groups'] = ['editors'];
            $profile['settings']['assistant'] = [
                'enabled' => true, 'endpoint' => 'https://model.example.org/v1/chat/completions', 'model' => 'example',
            ];
        }
        $workflow = [
            'prefix' => 'pub',
            'description' => 'Issue summary.',
            'steps' => [['id' => 'fetch', 'tool' => 'gh_item_1']],
        ];
        $profile['tools'] = [
            $workflow + ['name' => 'summary', 'permit' => ['editors']],
            $workflow + ['name' => 'pending', 'state' => 'hold'],
            $workflow + ['name' => 'private', 'policy' => 'deny'],
            $workflow + ['name' => 'secret', 'policy' => 'hidden'],
        ];
        (new Filesystem())->dumpFile($this->directory . '/gateway.yaml', Yaml::dump($profile, 8, 2));
    }
}
