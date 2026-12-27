<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Confirmation\Passwords;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Follow a challenged MCP operation through the actual browser and back to the shared execution gate. */
final class ConfirmationFlowTest extends WebTestCase
{
    private const ORIGIN = 'https://gateway.example.org';
    private const PROFILE = <<<'YAML'
        settings:
          public_url: https://gateway.example.org
          policy: permit
          confirmation: {request_ttl: 120, session_ttl: 900}
        users:
          - {id: alex, username: Alex, groups: [staff], token_hash: '%env(TEST_OWNER_HASH)%'}
        connections:
          - id: reviews
            name: Reviews
            prefix: rv
            type: openapi
            server: https://api.example.org
            specs: issues.yaml
            tools:
              - name: weekly
                alias_of: create_issue
                description: Open review
                permit: [staff]
                fixed: {project: handbook, body: {title: Review}}
                expose: [/body/labels]
                state: confirm
          - id: notes
            name: Notes
            type: http
            prefix: nt
            server: https://notes.example.org
            tools:
              - {name: write, method: POST, path: /write, description: Write}
        tools:
          - name: publish
            prefix: pub
            description: Publish review
            steps: [{id: submit, tool: rv_weekly}]
          - name: batch
            prefix: pub
            description: Batch
            steps: [{id: note, tool: nt_write}, {id: submit, tool: rv_weekly}]
        YAML;

    private string $path;
    private string $token;
    private KernelBrowser $client;
    private MockHttpClient $http;

    /** Isolate the vault and use an API description from the shipped examples. */
    protected function setUp(): void
    {
        $this->path = TemporaryDirectory::path();
        $files = new Filesystem();
        $files->dumpFile($this->path . '/main.yaml', self::PROFILE);
        $files->copy(__DIR__ . '/../../docs/examples/issues.yaml', $this->path . '/issues.yaml');
        $this->rotate();
        $this->client = self::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2))]);
        $this->client->disableReboot();
        $container = self::getContainer();
        $vault = new Vault($this->path . '/vault', base64_encode(random_bytes(32)));
        $container->set(Vault::class, $vault);
        $loader = new ConfigLoader(new YamlFiles($this->path, new ArrayAdapter()), 'main.yaml', $vault);
        $container->set(ConfigLoader::class, $loader);
        $container->set('cache.app', new ArrayAdapter());
        $container->set('asterism.upstream_client', $this->http = new MockHttpClient());
        ManualDiscovery::publish(self::getContainer(), 'reviews');
    }

    /** Discard synthetic credentials and request records. */
    protected function tearDown(): void
    {
        unset($_ENV['TEST_OWNER_HASH']);
        (new Filesystem())->remove($this->path);
        parent::tearDown();
    }

    /** Approving a bound alias consumes no request until an authorized client retries the exact action. */
    public function testApproveAcrossClients(): void
    {
        $question = $this->challenge();
        self::assertSame(120, $question['expires_in']);
        self::assertStringContainsString('asterism:password:issue ' . $question['id'], $question['message']);
        $this->login($question);
        $html = $this->client->getCrawler()->filterXPath('//pre[@aria-label="Tool arguments"]')->text();
        self::assertStringContainsString('handbook', $html);
        $this->post($question, 'approve');
        self::assertSame(0, $this->http->getRequestsCount());
        $this->rotate();
        $this->http->setResponseFactory($response = new JsonMockResponse(['created' => true]));
        self::assertSame(['created' => true], $this->direct(200)['result']);
        self::assertSame('https://api.example.org/projects/handbook/issues', $response->getRequestUrl());
        self::assertSame('confirmation_required', $this->direct(403)['error']);
        self::assertSame(1, $this->http->getRequestsCount());
    }

    /** A remembered answer cannot override a group change. */
    public function testRecheckGrants(): void
    {
        $question = $this->challenge('pub_publish');
        $this->login($question);
        $this->post($question, 'approve', ['remember' => '1', 'scope' => 'connection', 'minutes' => '7']);
        $profile = str_replace('permit: [staff]', 'deny: [staff]', self::PROFILE);
        file_put_contents($this->path . '/main.yaml', $profile);
        self::assertSame('unknown_tool', $this->direct(404)['error']);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** The nested challenge contains a review link but never repeats the successful write. */
    public function testPartialWorkflow(): void
    {
        $this->http->setResponseFactory(new JsonMockResponse(['written' => true]));
        $question = $this->challenge('pub_batch', true);
        $this->login($question);
        $this->post($question, 'deny', ['remember' => '1', 'scope' => 'tool']);
        self::assertSame('confirmation_denied', $this->direct(403)['error']);
        self::assertSame(1, $this->http->getRequestsCount());
    }

    /** Use the same user ID with a fresh API key and no browser sign-in. */
    private function rotate(): void
    {
        $this->token = bin2hex(random_bytes(20));
        $_ENV['TEST_OWNER_HASH'] = hash('sha256', $this->token);
    }

    /** @return array<string, mixed> Call a gateway or published tool without a browser session. */
    private function challenge(string $name = 'call', bool $partial = false): array
    {
        $args = 'call' === $name ? ['tool' => 'rv_weekly', 'arguments' => new \stdClass()] : new \stdClass();
        $this->client->jsonRequest('POST', self::ORIGIN . '/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $args],
        ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]);
        self::assertResponseIsSuccessful();
        $rpc = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['result'];
        self::assertTrue($rpc['isError']);
        $data = $rpc['structuredContent'];
        self::assertSame($data, json_decode($rpc['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
        if ($partial) {
            self::assertFalse($data['retryable']);
            self::assertSame(['note'], $data['completed']);
            self::assertSame('confirmation_required', $data['cause']);
        } else {
            self::assertSame('confirmation_required', $data['error']);
        }
        self::assertSame('rv_weekly', $data['confirmation']['tool']);
        self::assertStringNotContainsString('handbook', $rpc['content'][0]['text']);

        return $data['confirmation'];
    }

    /** @param array<string, mixed> $question Open the actual link, then issue a password out of band. */
    private function login(array $question): void
    {
        $this->client->request('GET', $question['url']);
        self::assertResponseIsSuccessful();
        $password = self::getContainer()->get(Passwords::class)->issue($question['id']);
        $this->post($question, 'login', ['password' => $password]);
    }

    /**
     * @param array<string, mixed> $question
     * @param array<string, string> $fields
     */
    private function post(array $question, string $action, array $fields = []): void
    {
        $csrf = $this->client->getCrawler()->filterXPath('//input[@name="csrf"]')->first()->attr('value');
        $this->client->request('POST', self::ORIGIN . '/confirm', $fields + [
            'action' => $action, 'csrf' => $csrf, 'id' => $question['id'], 'code' => $question['code'],
        ], [], ['HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        self::assertResponseIsSuccessful();
    }

    /** @return array<string, mixed> */
    private function direct(int $status): array
    {
        $this->client->request('POST', self::ORIGIN . '/api/tools/rv_weekly', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token, 'CONTENT_TYPE' => 'application/json',
        ], '{}');
        self::assertResponseStatusCodeSame($status);

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
