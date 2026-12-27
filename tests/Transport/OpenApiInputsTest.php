<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\ManualDiscovery;
use App\Tests\Fixtures\TemporaryDirectory;
use cebe\openapi\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Check the shared argument contract against the actual requests sent by both transports.
 *
 * @phpstan-type Overrides array{
 *     tags?: list<string>, flags?: list<string>, project?: int, status?: string,
 *     body?: array{limit?: int, link?: string}
 * }
 */
final class OpenApiInputsTest extends WebTestCase
{
    private const TOOL = 'tr_save_filter';
    private const PATH = '/api/tools/' . self::TOOL;
    private const INPUT = [
        'project' => 9007199254740991, 'tags' => ['a&b', 'x+y z=1'], 'flags' => [true, false],
        'status' => 'closed', 'body' => ['limit' => 2147483647, 'link' => 'https://docs.example.org/issue'],
    ];
    private KernelBrowser $client;
    private MockHttpClient $http;
    private string $directory;

    /** Isolate the profile, application cache and every HTTP exchange. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $files = new Filesystem();
        $files->copy(__DIR__ . '/../../docs/examples/issue-filters.yaml', $this->directory . '/filters.yaml');
        $files->dumpFile($this->directory . '/gateway.yaml', <<<'YAML'
            settings: {policy: permit}
            users:
              - {id: alex, username: alex, token_hash: '%env(TEST_ALEX_HASH)%'}
            connections:
              - id: tracker
                prefix: tr
                type: openapi
                name: Issues
                server: 'https://tracker.example.org/v1'
                specs: filters.yaml
            YAML);
        $key = bin2hex(random_bytes(20));
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', $key);
        $this->client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer ' . $key]);
        $this->client->disableReboot();
        $loader = new ConfigLoader(new YamlFiles($this->directory, new ArrayAdapter()), 'gateway.yaml');
        self::getContainer()->set(ConfigLoader::class, $loader);
        self::getContainer()->set('cache.app', new ArrayAdapter());
        $this->http = new MockHttpClient();
        self::getContainer()->set('asterism.upstream_client', $this->http);
        ManualDiscovery::publish(self::getContainer(), 'tracker');
    }

    /** Remove the synthetic verifier and local profile. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** OpenAPI and MCP publish the same effective numeric bounds and merged object schema. */
    public function testPublishedContract(): void
    {
        $this->client->request('GET', '/openapi.json');
        self::assertResponseIsSuccessful();
        $json = $this->client->getResponse()->getContent();
        self::assertTrue(Reader::readFromJson($json)->validate());
        $paths = json_decode($json, true, flags: JSON_THROW_ON_ERROR)['paths'];
        self::assertArrayHasKey(self::PATH, $paths);
        $input = $paths[self::PATH]['post']['requestBody']['content']['application/json']['schema'];
        self::assertSame($input, $this->mcp('help', ['tool' => self::TOOL])['inputSchema']);
        $fields = $input['properties'];
        self::assertSame(1, $fields['project']['minimum']);
        self::assertSame(9007199254740991, $fields['project']['maximum']);
        self::assertSame(2147483647, $fields['body']['properties']['limit']['maximum']);
        self::assertSame('uri', $fields['body']['properties']['link']['format']);
        self::assertEqualsCanonicalizing(['link', 'limit'], $fields['body']['required']);
        self::assertSame('array', $fields['tags']['type']);
        self::assertSame(1, $fields['tags']['minItems']);
        self::assertSame('boolean', $fields['flags']['items']['type']);
        self::assertSame(['open', 'closed'], $fields['status']['enum']);
        self::assertSame('open', $fields['status']['default']);
        self::assertSame(1, $fields['status']['minLength']);
    }

    /** Repeat exploded names and separate packed values with literal commas. Never inject the default. */
    public function testWireFormat(): void
    {
        $this->http->setResponseFactory(static function (
            string $method,
            string $url,
            array $options,
        ): JsonMockResponse {
            self::assertSame('POST', $method);
            self::assertSame(
                'https://tracker.example.org/v1/projects/9007199254740991/filters'
                    . '?tags=a%26b&tags=x%2By%20z%3D1&flags=true,false',
                $url,
            );
            self::assertSame(self::INPUT['body'], json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR));

            return new JsonMockResponse(['saved' => true]);
        });
        $input = self::INPUT;
        unset($input['status']);
        $response = $this->mcp('call', ['tool' => self::TOOL, 'arguments' => $input]);
        self::assertSame(['result' => ['saved' => true]], $response);
        $this->client->jsonRequest('POST', self::PATH, $input);
        self::assertResponseIsSuccessful();
        self::assertSame($response, json_decode($this->client->getResponse()->getContent(), true));
        self::assertSame(2, $this->http->getRequestsCount());
    }

    /**
     * Both transports reject invalid input before sending the upstream request.
     *
     * @param Overrides $overrides
     */
    #[DataProvider('invalidArguments')]
    public function testValidation(array $overrides): void
    {
        $input = $overrides + self::INPUT;
        self::assertSame(
            'invalid_arguments',
            $this->mcp('call', ['tool' => self::TOOL, 'arguments' => $input])['error'],
        );
        $this->client->jsonRequest('POST', self::PATH, $input);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** @return iterable<string, array{Overrides}> */
    public static function invalidArguments(): iterable
    {
        yield 'nonempty arrays' => [['tags' => []]];
        yield 'array bound' => [['tags' => array_fill(0, 6, 'x')]];
        yield 'array type' => [['flags' => ['true']]];
        yield 'integer range' => [['project' => 9007199254740992]];
        yield 'narrower bound' => [['project' => 0]];
        yield 'enum' => [['status' => 'new']];
        yield 'base property' => [['body' => ['link' => 'https://example.org']]];
        yield 'new property' => [['body' => ['limit' => 2]]];
        yield 'int32' => [['body' => ['limit' => 2147483648] + self::INPUT['body']]];
        yield 'invalid uri' => [['body' => ['link' => '/relative'] + self::INPUT['body']]];
    }

    /**
     * Call the ordinary MCP help and execution routes.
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
}
