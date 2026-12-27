<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;

/** Exercise the operator boundary and transport a draft into an isolated installation by hand. */
final class ConfigToolTest extends WebTestCase
{
    private const PROFILE = <<<'YAML'
        settings:
          policy: permit
          config: {permit: [operators], deny: [suspended]}
        users:
          - {id: alex, username: alex, groups: [operators], token_hash: '%env(TEST_ALEX_HASH)%'}
        connections:
          - id: tracker
            prefix: tr
            name: Tracker
            type: openapi
            server: https://tracker.example.org
            specs: issues.yaml
            tools:
              - {name: list_issues, policy: hidden}
        YAML;
    private const ALIAS = [
        'action' => 'generate', 'kind' => 'alias', 'service' => 'tracker',
        'definition' => [
            'name' => 'weekly', 'alias_of' => 'create_issue', 'description' => 'Submit weekly review',
            'fixed' => ['project' => 'internal', 'body' => ['title' => 'Weekly review']],
            'expose' => ['/body/labels'],
        ],
    ];

    private string $directory;
    private KernelBrowser $client;
    private MockHttpClient $http;
    private Filesystem $files;

    /** Reload the same temporary profile and cache on every request. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $this->files = new Filesystem();
        $this->files->copy(__DIR__ . '/../../docs/examples/issues.yaml', $this->directory . '/issues.yaml');
        $this->files->dumpFile($this->directory . '/gateway.yaml', self::PROFILE);
        $key = bin2hex(random_bytes(20));
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', $key);
        $this->client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer ' . $key]);
        $this->client->disableReboot();
        $loader = new ConfigLoader(new YamlFiles($this->directory, new ArrayAdapter()), 'gateway.yaml');
        self::getContainer()->set(ConfigLoader::class, $loader);
        self::getContainer()->set('cache.app', new ArrayAdapter());
        self::getContainer()->set('asterism.upstream_client', $this->http = new MockHttpClient());
        ManualDiscovery::publish(self::getContainer(), 'tracker');
    }

    /** Discard synthetic user and reviewed files. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH']);
        $this->files->remove($this->directory);
        parent::tearDown();
    }

    /** Raw names are available for drafting. No read or draft authorizes a call. */
    public function testOperatorDraft(): void
    {
        $this->client->request('GET', '/openapi.json?mode=compact');
        $schema = $this->response()->paths->{'/api/config'}->post->requestBody->content->{'application/json'}->schema;
        $help = $this->rpc('help')->result->structuredContent;
        self::assertEquals($schema, array_column($help->tools, 'inputSchema', 'name')['config']);
        $args = ['action' => 'inventory', 'service' => 'tracker', 'detail' => 'full'];
        $this->client->jsonRequest('POST', '/api/config', $args);
        $page = $this->response();
        self::assertEquals($page, $this->rpc('config', $args)->result->structuredContent);
        $items = array_column($page->items, null, 'name');
        self::assertSame('hidden', $items['list_issues']->access);
        self::assertSame('unselected', $items['create_issue']->access);
        self::assertObjectHasProperty('body', $items['create_issue']->inputSchema->properties);
        $result = $this->rpc('config', self::ALIAS)->result;
        self::assertFalse($result->isError);
        $draft = $result->structuredContent;
        self::assertEquals($draft, json_decode($result->content[0]->text));
        self::assertSame('asterism://config/' . $draft->filename, $result->content[1]->resource->uri);
        self::assertSame('application/yaml', $result->content[1]->resource->mimeType);
        self::assertSame($draft->yaml, $result->content[1]->resource->text);
        self::assertSame('config/asterism/fragments/' . $draft->filename, $draft->path);
        $this->client->jsonRequest('POST', '/api/config', self::ALIAS);
        self::assertEquals($draft, $this->response());
        self::assertDirectoryDoesNotExist($this->directory . '/asterism/fragments');
        $this->assertBlocked('tr_weekly');
        $this->files->dumpFile($this->directory . '/asterism/fragments/' . $draft->filename, $draft->yaml);
        $details = $this->rpc('help', ['tool' => 'tr_weekly'])->result->structuredContent;
        self::assertSame('Submit weekly review', $details->description);
        $this->assertBlocked('tr_list_issues');
        $this->assertBlocked('tr_create_issue');
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** Editing the profile removes administrative discovery and direct dispatch on the next request. */
    #[TestWith(['groups: [readers]'])]
    #[TestWith(['groups: [operators, suspended]'])]
    public function testAccessRevocation(string $groups): void
    {
        $schema = $this->rpc('config', ['action' => 'schema'])->result->structuredContent->schema;
        self::assertObjectHasProperty('connections', $schema->properties);
        $profile = str_replace('groups: [operators]', $groups, self::PROFILE);
        $this->files->dumpFile($this->directory . '/gateway.yaml', $profile);
        $this->client->request('GET', '/openapi.json');
        self::assertObjectNotHasProperty('/api/config', $this->response()->paths);
        $help = $this->rpc('help')->result->structuredContent;
        self::assertNotContains('config', array_column($help->tools, 'name'));
        self::assertObjectHasProperty('error', $this->rpc('config', ['action' => 'inventory']));
        $this->client->jsonRequest('POST', '/api/config', self::ALIAS);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('unknown_tool', $this->response()->error);
    }

    /** @param array<string, mixed> $overrides Invalid documents must stay outside generated files. */
    #[TestWith([['action' => 'apply']])]
    #[TestWith([['action' => 'generate', 'kind' => 'tool', 'definition' => ['file' => '../private.yaml']]])]
    #[TestWith([['service' => '../tracker']])]
    #[TestWith([['definition' => ['name' => 'a', 'alias_of' => 'a', 'description' => 'Cycle']]])]
    #[TestWith([['definition' => ['name' => 'a', 'alias_of' => 'missing', 'description' => 'Missing']]])]
    public function testRejectedDraft(array $overrides): void
    {
        $this->client->jsonRequest('POST', '/api/config', $overrides + self::ALIAS);
        self::assertResponseStatusCodeSame(400);
        self::assertObjectNotHasProperty('yaml', $this->response());
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** Check execution independently of catalog visibility. */
    private function assertBlocked(string $name): void
    {
        $args = ['tool' => $name, 'arguments' => new \stdClass()];
        self::assertSame('unknown_tool', $this->rpc('call', $args)->result->structuredContent->error);
    }

    /** @param array<string, mixed> $arguments Send a request using the real SDK. */
    private function rpc(string $tool, array $arguments = []): \stdClass
    {
        $this->client->jsonRequest('POST', '/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => (object) $arguments],
        ]);
        self::assertResponseIsSuccessful();

        return $this->response();
    }

    /** Keep empty objects distinguishable from lists. */
    private function response(): \stdClass
    {
        return json_decode($this->client->getResponse()->getContent(), flags: JSON_THROW_ON_ERROR);
    }
}
