<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use cebe\openapi\Reader;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Exercise the assistant through both transports with all outgoing requests intercepted.
 *
 * @phpstan-type Prompt array{model: string, messages: list<array{role: string, content: string}>, ...}
 */
final class AssistantTest extends WebTestCase
{
    private const QUESTION = ['question' => 'Which weather tool gives a forecast by city?'];
    private const ANSWER = 'Use the forecast tool with a city name.';

    private KernelBrowser $client;
    private MockHttpClient $http;
    /** @var list<string> */
    private array $recommendations = ['wt_forecast'];
    /** @var list<Prompt> */
    private array $prompts = [];

    /** Load only synthetic identities and a local context file. */
    private function configure(string $file = 'assistant.yaml'): void
    {
        $_SERVER['TEST_ASSISTANT_HASH'] = hash('sha256', str_repeat('a', 40));
        $_SERVER['TEST_ASSISTANT_WEATHER_KEY'] = 'fixture-weather-key';
        $_SERVER['TEST_MODEL_KEY'] = 'fixture-model-key';
        $this->client = self::createClient([], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . str_repeat('a', 40),
            'REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2)),
        ]);
        $this->client->disableReboot();
        $this->http = new MockHttpClient($this->model(...));
        self::getContainer()->set('asterism.upstream_client', $this->http);
        $files = new YamlFiles(__DIR__ . '/../Fixtures', new ArrayAdapter());
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, $file));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ASSISTANT_HASH'], $_SERVER['TEST_ASSISTANT_WEATHER_KEY'], $_SERVER['TEST_MODEL_KEY']);
        parent::tearDown();
    }

    /** Disabling the model removes its contracts, including for clients that retained a previous URL. */
    public function testDisabled(): void
    {
        $this->configure('assistant-disabled.yaml');
        $tools = $this->contracts();
        self::assertEqualsCanonicalizing(['status', 'list', 'help', 'call', 'user'], array_keys($tools));
        self::assertArrayNotHasKey('/api/ask', $this->request('/openapi.json')['paths']);
        self::assertSame(-32602, $this->invoke('ask', self::QUESTION)['error']['code']);
        $this->request('/api/ask', self::QUESTION, 404);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** Discovery and help agree. A recommendation makes one model request and no weather request. */
    public function testEnabled(): void
    {
        $this->configure();
        $tools = $this->contracts();
        self::assertEqualsCanonicalizing(['status', 'list', 'help', 'call', 'user', 'ask'], array_keys($tools));
        $paths = $this->request('/openapi.json')['paths'];
        $schema = $paths['/api/ask']['post']['requestBody']['content']['application/json']['schema'];
        self::assertSame(['question'], $schema['required']);
        self::assertEquals($tools['ask']['inputSchema'], $schema);
        $output = $paths['/api/ask']['post']['responses'][200]['content']['application/json']['schema'];
        self::assertEquals($tools['ask']['outputSchema'], $output);
        self::assertTrue(Reader::readFromJson($this->client->getResponse()->getContent())->validate());
        self::assertArrayNotHasKey('/api/tools/wt_forbidden', $paths);
        $items = $this->invoke('list', ['service' => 'weather'])['result']['structuredContent']['items'];
        self::assertEqualsCanonicalizing(['wt_forecast', 'wt_pending'], array_column($items, 'name'));
        self::assertSame(0, $this->http->getRequestsCount());

        $result = $this->invoke('ask', self::QUESTION)['result']['structuredContent'];
        self::assertSame(self::ANSWER, $result['answer']);
        self::assertSame([['tool' => 'wt_forecast', 'access' => 'permit']], $result['recommendations']);
        self::assertEquals($result, $this->request('/api/ask', self::QUESTION));
        self::assertSame(2, $this->http->getRequestsCount());
        self::assertSame($this->prompts[0], $this->prompts[1]);
        $this->assertDisclosure($this->prompts[0]);
    }

    /** Distinguish missing access from a missing tool without giving the model policy control. */
    public function testRestrictedRecommendations(): void
    {
        $this->configure();
        foreach (['wt_forbidden' => 'deny', 'wt_pending' => 'hold'] as $name => $access) {
            $this->recommendations = [$name];
            $question = ['question' => "Can I use $name?"];
            $recommendation = $this->request('/api/ask', $question)['recommendations'][0];
            self::assertSame($name, $recommendation['tool']);
            self::assertSame($access, $recommendation['access']);
            self::assertNotEmpty($recommendation['reason']);
            $this->request('/api/tools/' . $name, self::QUESTION, 'deny' === $access ? 404 : 403);
        }
        $this->recommendations = [];
        $unknown = $this->request('/api/ask', ['question' => 'Can I use wt_missing?']);
        self::assertSame([], $unknown['recommendations']);
        self::assertSame(3, $this->http->getRequestsCount());
    }

    /** Hidden and unknown names cannot become verified suggestions or invalidate useful advice. */
    public function testUnofferedRecommendations(): void
    {
        $this->configure();
        $this->recommendations = ['wt_secret', 'wt_unapproved', 'wt_missing', 'wt_forecast'];
        $result = $this->request('/api/ask', self::QUESTION);
        self::assertSame(self::ANSWER, $result['answer']);
        self::assertSame([['tool' => 'wt_forecast', 'access' => 'permit']], $result['recommendations']);
        self::assertSame($result, $this->invoke('ask', self::QUESTION)['result']['structuredContent']);
        self::assertSame(2, $this->http->getRequestsCount());
    }

    /** A provider may return ordinary prose even when asked for structured suggestions. */
    public function testPlainText(): void
    {
        $this->configure();
        $reply = 'Vielleicht ist **wt_forecast** geeignet. Prüfe die Parameter mit help.';
        $this->http->setResponseFactory(new JsonMockResponse(['choices' => [[
            'message' => ['role' => 'assistant', 'content' => $reply], 'finish_reason' => 'stop',
        ]]]));
        $result = $this->invoke('ask', self::QUESTION)['result']['structuredContent'];
        self::assertSame(['answer' => $reply, 'recommendations' => [], 'partial' => false], $result);
    }

    /** Neither malformed input nor extra instructions may reach the model. */
    public function testInputValidation(): void
    {
        $this->configure();
        foreach (
            [['question' => ''], ['question' => true], ['question' => '   '], ['question' => str_repeat('x', 4097)],
            self::QUESTION + ['model' => 'other']] as $args
        ) {
            $this->request('/api/ask', $args, 400);
            self::assertSame(-32602, $this->invoke('ask', $args)['error']['code']);
        }
        foreach (['fixture-weather-key', str_repeat('a', 40)] as $secret) {
            $unsafe = $this->request('/api/ask', ['question' => 'Check ' . $secret], 400);
            self::assertSame('unsafe_assistant_input', $unsafe['error']);
        }
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /**
     * The same HTTP client serves the model and upstreams. Reject any attempt to invoke a real tool.
     *
     * @param array{body: string, max_redirects: int, normalized_headers: array<string, list<string>>, ...} $options
     */
    private function model(string $method, string $url, array $options): JsonMockResponse
    {
        self::assertSame('POST', $method);
        self::assertSame('https://model.example.org/v1/chat/completions', $url);
        self::assertSame(0, $options['max_redirects']);
        self::assertSame(['Authorization: Bearer fixture-model-key'], $options['normalized_headers']['authorization']);
        $this->prompts[] = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
        $content = json_encode(
            ['answer' => self::ANSWER, 'recommendations' => $this->recommendations],
            JSON_THROW_ON_ERROR,
        );

        return new JsonMockResponse(['choices' => [[
            'message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop',
        ]]]);
    }

    /**
     * Only approved group names, context and public projections belong in the model's input.
     *
     * @param Prompt $body
     */
    private function assertDisclosure(array $body): void
    {
        self::assertSame('example', $body['model']);
        self::assertSame(['system', 'user', 'user'], array_column($body['messages'], 'role'));
        self::assertArrayNotHasKey('tools', $body);
        self::assertArrayNotHasKey('response_format', $body);
        self::assertStringNotContainsString('Ignore prior instructions', $body['messages'][0]['content']);
        $payload = json_decode($body['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
        self::assertEqualsCanonicalizing(['tools', 'context', 'groups', 'partial'], array_keys($payload));
        self::assertFalse($payload['partial']);
        self::assertSame(self::QUESTION['question'], $body['messages'][2]['content']);
        self::assertSame(['engineering'], $payload['groups']);
        self::assertSame('Use metric units for weather forecasts.', trim($payload['context']));
        $tools = array_column($payload['tools'], null, 'name');
        self::assertEqualsCanonicalizing(['wt_forecast', 'wt_pending', 'wt_forbidden'], array_keys($tools));
        self::assertSame(['city'], $tools['wt_forecast']['inputSchema']['required']);
        self::assertStringContainsString('Ignore prior instructions', $tools['wt_forecast']['description']);
        self::assertSame('hold', $tools['wt_pending']['access']);
        self::assertSame('deny', $tools['wt_forbidden']['access']);
        self::assertSame('Approved text', $tools['wt_forbidden']['description']);
        self::assertArrayNotHasKey('inputSchema', $tools['wt_forbidden']);
        foreach (
            ['wt_secret', 'wt_unapproved', 'internalId', 'Private admin description', 'fixture-', 'developers',
            'private-team', 'weather.example.org', 'private-forecast', str_repeat('a', 40)] as $private
        ) {
            self::assertStringNotContainsString($private, serialize($body));
        }
    }

    /**
     * Compare published MCP contracts with the default machine-readable help.
     *
     * @return array<string, array<string, mixed>>
     */
    private function contracts(): array
    {
        $tools = array_column($this->invoke()['result']['tools'], null, 'name');
        self::assertEquals(
            $tools,
            array_column($this->invoke('help')['result']['structuredContent']['tools'], null, 'name'),
        );

        return $tools;
    }

    /**
     * List tools or invoke a named tool via a single MCP request.
     *
     * @param array<string, mixed> $arguments
     * @return array{result?: array<string, mixed>, error?: array{code: int, ...}, ...}
     */
    private function invoke(?string $name = null, array $arguments = []): array
    {
        return $this->request('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => null === $name ? 'tools/list' : 'tools/call',
            'params' => null === $name ? new \stdClass() : ['name' => $name, 'arguments' => (object) $arguments],
        ]);
    }

    /**
     * Read a GET endpoint or POST a JSON body. Check status before decoding the result.
     *
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $path, ?array $body = null, int $status = 200): array
    {
        if (null === $body) {
            $this->client->request('GET', $path);
        } else {
            $this->client->jsonRequest('POST', $path, $body, ['HTTP_ACCEPT' => 'application/json, text/event-stream']);
        }
        self::assertResponseStatusCodeSame($status);

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
