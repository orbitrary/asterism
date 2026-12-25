<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Gateway\Activity;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use cebe\openapi\Reader;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Execute the documented nested workflow against two independent, synthetic services. */
final class WorkflowExecutionTest extends WebTestCase
{
    private KernelBrowser $client;
    private MockHttpClient $upstream;
    private string $root;
    /** @var list<string> */
    private array $requestIds = [];
    private int $writes = 0;
    private int $writeStatus = 201;
    private mixed $count = 7;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/asterism-' . bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->copy(__DIR__ . '/../../docs/examples/workflows.yaml', $this->root . '/gateway.yaml');
        $files->copy(__DIR__ . '/../../docs/examples/issues.yaml', $this->root . '/asterism/issues.yaml');
        $_SERVER['ASTERISM_ALEX_HASH'] = hash('sha256', str_repeat('a', 40));
        $this->client = self::createClient([], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . str_repeat('a', 40),
            'REMOTE_ADDR' => '192.0.2.' . random_int(1, 254),
        ]);
        $this->client->disableReboot();
        $loader = new ConfigLoader(new YamlFiles($this->root, new ArrayAdapter()), 'gateway.yaml');
        self::getContainer()->set(ConfigLoader::class, $loader);
        $this->upstream = new MockHttpClient($this->respond(...));
        self::getContainer()->set('asterism.upstream_client', $this->upstream);
        ManualDiscovery::publish(self::getContainer(), 'tracker', 'local-alex');
    }

    protected function tearDown(): void
    {
        unset($_SERVER['ASTERISM_ALEX_HASH']);
        (new Filesystem())->remove($this->root);
        parent::tearDown();
    }

    /** A cache failure after a successful write must never make that write appear to have failed. */
    public function testUnavailableActivityCache(): void
    {
        $cache = $this->createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willThrowException(new CacheException('unavailable'));
        self::getContainer()->set(Activity::class, new Activity(
            $cache,
            new MockClock(),
            new LockFactory(new InMemoryStore()),
            new NullLogger()
        ));
        $this->grantWrites();
        $data = $this->report(['archive' => true], 200);
        self::assertSame(['report', 'save'], $data['completed']);
        self::assertSame(1, $this->writes);
    }

    /** Correlate a nested workflow and its two HTTP calls without trusting the incoming header. */
    public function testWorkflowRequestId(): void
    {
        $this->client->setServerParameter('HTTP_X_REQUEST_ID', str_repeat('a', 24));
        $this->report([], 200);
        $id = $this->client->getResponse()->headers->get('X-Request-ID');
        self::assertMatchesRegularExpression('/^[a-f0-9]{24}$/', (string) $id);
        self::assertNotSame(str_repeat('a', 24), $id);
        self::assertSame([$id, $id], $this->requestIds);

        $this->client->jsonRequest('POST', '/api/user', ['action' => 'profile']);
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertNotSame($id, $response->headers->get('X-Request-ID'));
        $activity = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['activity'];
        self::assertSame(array_fill(0, 4, $id), array_column(array_slice($activity, 0, 4), 'request_id'));
    }

    /** Clients need to distinguish failed dependencies from ordinary argument errors. */
    public function testWorkflowDocument(): void
    {
        $this->client->request('GET', '/openapi.json');
        self::assertResponseIsSuccessful();
        $body = $this->client->getResponse()->getContent();
        self::assertTrue(Reader::readFromJson($body)->validate());
        $paths = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['paths'];
        foreach (['/api/tools/pub_report', '/api/tools/rpt_summary', '/api/call'] as $path) {
            self::assertArrayHasKey(424, $paths[$path]['post']['responses']);
        }
        self::assertArrayNotHasKey(424, $paths['/api/tools/dir_lookup']['post']['responses']);
        self::assertStringNotContainsString('dir_archive', $body);
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    /** Omitted or false flags skip the write. Only the declared output leaves the workflow. */
    public function testReadOnlyReport(): void
    {
        foreach ([[], ['archive' => false]] as $options) {
            $data = $this->report($options, 200);
            self::assertSame([
                'result' => ['project' => 'asterism', 'open' => 7],
                'completed' => ['report'],
                'skipped' => ['save'],
            ], $data);
        }
        self::assertSame(4, $this->upstream->getRequestsCount());
        self::assertSame(0, $this->writes);
    }

    /** A root permission never authorizes a restricted step. Apply new group rules on the next request. */
    public function testSecondStepDeniedThenGranted(): void
    {
        $error = $this->report(['archive' => true], 424);
        self::assertSame([
            'error' => 'workflow_failed',
            'cause' => 'unknown_tool',
            'failed_step' => 'save',
            'completed' => ['report'],
            'skipped' => [],
            'retryable' => false,
        ], $error);
        self::assertSame(2, $this->upstream->getRequestsCount());
        self::assertSame(0, $this->writes);
        $this->grantWrites();
        $data = $this->report(['archive' => true], 200);
        self::assertSame(['report', 'save'], $data['completed']);
        self::assertSame(['project' => 'asterism', 'open' => 7], $data['result']);
        self::assertSame(1, $this->writes);
    }

    /** Invalid data from a previous service cannot be coerced into a valid argument. */
    public function testMappedInputValidation(): void
    {
        $this->grantWrites();
        $this->count = '7';
        $error = $this->report(['archive' => true], 424);
        self::assertSame('invalid_arguments', $error['cause']);
        self::assertSame('save', $error['failed_step']);
        self::assertSame(0, $this->writes);
    }

    /** A failed mutation is never replayed. Both transports report progress without earlier results. */
    public function testFailedWrite(): void
    {
        $this->grantWrites();
        $this->writeStatus = 503;
        $failure = $this->report(['archive' => true], 424);
        self::assertFalse($this->client->getResponse()->headers->has('Retry-After'));
        self::assertSame('upstream_rejected', $failure['cause']);
        self::assertSame(['report'], $failure['completed']);
        self::assertFalse($failure['retryable']);
        self::assertSame(1, $this->writes);

        $this->client->jsonRequest('POST', '/mcp', [
            'jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1,
            'params' => ['name' => 'pub_report', 'arguments' => ['name' => 'Project', 'archive' => true]],
        ]);
        self::assertResponseIsSuccessful();
        $result = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['result'];
        self::assertTrue($result['isError']);
        self::assertSame($failure, $result['structuredContent']);
        self::assertSame($failure, json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(2, $this->writes);
    }

    /** A nested failure keeps each scope's completed IDs, without leaking a private service name. */
    public function testNestedFailure(): void
    {
        $this->edit('      - name: list_issues', "      - name: list_issues\n        state: hold");
        $error = $this->report(['archive' => true], 424);
        self::assertSame('report', $error['failed_step']);
        self::assertSame([], $error['completed']);
        self::assertSame('tool_on_hold', $error['nested']['cause']);
        self::assertSame('issues', $error['nested']['failed_step']);
        self::assertSame(['project'], $error['nested']['completed']);
        self::assertSame(1, $this->upstream->getRequestsCount());
    }

    /** A group change requires a fresh manual listing for this private connection. */
    private function grantWrites(): void
    {
        $this->edit('groups: [developers]', 'groups: [developers, writers]');
        ManualDiscovery::publish(self::getContainer(), 'tracker', 'local-alex');
    }

    /** Simulate a deployment during normal request handling. */
    private function edit(string $from, string $to): void
    {
        $file = $this->root . '/gateway.yaml';
        file_put_contents($file, str_replace($from, $to, file_get_contents($file)));
    }

    /**
     * Read the direct HTTP result and check that private data stayed out.
     *
     * @param array{archive?: bool} $options
     * @return array{
     *     completed: list<string>, skipped: list<string>, result?: array{project: string, open: int},
     *     error?: string, cause?: string, failed_step?: string, retryable?: bool,
     *     nested?: array{cause: string, failed_step: string, completed: list<string>, ...}
     * }
     */
    private function report(array $options, int $status): array
    {
        $this->client->jsonRequest('POST', '/api/tools/pub_report', ['name' => 'Project'] + $options);
        self::assertResponseStatusCodeSame($status);
        $body = $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('confidential', $body);
        self::assertStringNotContainsString('dir_archive', $body);

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Check mapped requests and count each mutation attempt, including failures.
     *
     * @param array{headers: list<string>, body?: string, ...} $options
     */
    private function respond(string $method, string $url, array $options): JsonMockResponse
    {
        self::assertStringNotContainsString('Authorization:', implode(' ', $options['headers']));
        foreach ($options['headers'] as $header) {
            if (str_starts_with($header, 'X-Request-ID: ')) {
                $this->requestIds[] = substr($header, strlen('X-Request-ID: '));
            }
        }
        if ('GET' === $method) {
            return match ($url) {
                'https://directory.example.org/projects?name=Project' => new JsonMockResponse([
                    'key' => 'asterism',
                    'note' => 'confidential',
                ]),
                'https://tracker.example.org/v1/projects/asterism/issues?state=open' => new JsonMockResponse([
                    'total' => $this->count,
                ]),
                default => self::fail('Unexpected workflow read.'),
            };
        }
        ++$this->writes;
        self::assertSame('POST', $method);
        self::assertSame('https://directory.example.org/reports', $url);
        self::assertSame(['project' => 'asterism', 'open' => 7], json_decode($options['body'], true));

        return new JsonMockResponse(['message' => 'confidential'], ['http_code' => $this->writeStatus]);
    }
}
