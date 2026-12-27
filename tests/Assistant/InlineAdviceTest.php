<?php

declare(strict_types=1);

namespace App\Tests\Assistant;

use App\Access\Decision;
use App\Access\Principal;
use App\Assistant\Assistant;
use App\Assistant\ModelClient;
use App\Catalog\Catalog;
use App\Configuration\AssistantSettings;
use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\YamlFiles;
use App\Discovery\Discovery;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Exercise the documented Luna configuration without sending a question or a key to a real endpoint.
 *
 * @phpstan-type Call array{id: string, type: string, function: array{name: string, arguments: string}}
 */
final class InlineAdviceTest extends KernelTestCase
{
    private const ADVICE = '{"answer":"Ask the weather service owner.","recommendations":["wt_publish","wt_unknown"]}';
    private const CALL = [
        'id' => 'call_fixture', 'type' => 'function',
        'function' => ['name' => 'asterism_advice', 'arguments' => self::ADVICE],
    ];

    /** The function is a return format. Even a denied suggestion produces no upstream call or second completion. */
    public function testExample(): void
    {
        $catalog = $this->example();
        $response = $this->response([self::CALL]);
        $http = new MockHttpClient($response);
        $reply = (new Assistant(new ModelClient($http)))->ask($catalog, 'Which tool can publish a weather warning?');
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame('https://model.example.org/v1/chat/completions', $response->getRequestUrl());
        $body = json_decode($response->getRequestOptions()['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('gpt-6-luna', $body['model']);
        self::assertSame('none', $body['reasoning_effort']);
        self::assertFalse($body['parallel_tool_calls']);
        self::assertArrayNotHasKey('response_format', $body);
        self::assertSame(['type' => 'function', 'function' => ['name' => 'asterism_advice']], $body['tool_choice']);
        self::assertCount(1, $body['tools']);
        self::assertSame('function', $body['tools'][0]['type']);
        $function = $body['tools'][0]['function'];
        self::assertSame('asterism_advice', $function['name']);
        self::assertTrue($function['strict']);
        self::assertFalse($function['parameters']['additionalProperties']);
        self::assertSame(['answer', 'recommendations'], $function['parameters']['required']);
        self::assertSame('Ask the weather service owner.', $reply['answer']);
        self::assertSame(['wt_publish'], array_column($reply['recommendations'], 'tool'));
        self::assertSame('deny', $reply['recommendations'][0]['access']);
        self::assertNotEmpty($reply['recommendations'][0]['reason']);
    }

    /** A text-only Open WebUI route needs no function registration or forced response format. */
    public function testTextMode(): void
    {
        $endpoint = 'https://webui.example.org/api/chat/completions';
        $settings = new AssistantSettings($endpoint, 'gpt-6-luna', reasoningEffort: 'none');
        $config = new GatewayConfig([], [], Decision::Deny, [], assistant: $settings);
        $catalog = new Catalog(
            new Principal('local', 'local', []),
            $config,
            self::getContainer()->get(Discovery::class)
        );
        $response = new JsonMockResponse(['choices' => [[
            'message' => ['role' => 'assistant', 'content' => 'Please check the catalog.'], 'finish_reason' => 'stop',
        ]]]);
        $http = new MockHttpClient($response);
        $reply = (new Assistant(new ModelClient($http)))->ask($catalog, 'Which tools are available?');
        self::assertSame('Please check the catalog.', $reply['answer']);
        self::assertSame([], $reply['recommendations']);
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame($endpoint, $response->getRequestUrl());
        $body = json_decode($response->getRequestOptions()['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertEqualsCanonicalizing(['model', 'messages', 'reasoning_effort'], array_keys($body));
        self::assertSame('none', $body['reasoning_effort']);
    }

    /**
     * Reject ambiguous messages and unexpected function names before interpreting any arguments.
     *
     * @param list<Call> $calls
     */
    #[DataProvider('invalidCalls')]
    public function testRefuseUnexpectedCalls(array $calls, bool $enabled = true, ?string $text = null): void
    {
        $settings = new AssistantSettings(
            'https://model.example.org/v1/chat/completions',
            'fixture',
            inlineTool: $enabled
        );
        $client = new ModelClient(new MockHttpClient($this->response($calls, $text)));
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('invalid_assistant_response');
        $client->complete($settings, '{}', new Deadline());
    }

    /** @return iterable<string, array{0: list<Call>, 1?: bool, 2?: string}> */
    public static function invalidCalls(): iterable
    {
        yield 'disabled' => [[self::CALL], false];
        yield 'multiple' => [[self::CALL, self::CALL]];
        yield 'empty' => [[]];
        yield 'mixed result' => [[self::CALL], true, 'Other content'];
        yield 'upstream function' => [[
            ['function' => ['name' => 'wt_publish', 'arguments' => self::ADVICE]] + self::CALL,
        ]];
        foreach (
            [
                '{', '{}', '{"answer":"Use it","recommendations":{},"action":"call"}',
                '{"answer":"Use it","recommendations":[{"tool":"wt_publish","access":"permit"}]}'
            ] as $index => $arguments
        ) {
            yield 'invalid arguments ' . $index => [[
                ['function' => ['name' => 'asterism_advice', 'arguments' => $arguments]] + self::CALL,
            ]];
        }
    }

    /**
     * Simulate a single completed Chat Completions message with JSON-encoded function arguments.
     *
     * @param list<Call> $calls
     */
    private function response(array $calls, ?string $content = null): JsonMockResponse
    {
        return new JsonMockResponse(['choices' => [[
            'index' => 0, 'finish_reason' => 'tool_calls',
            'message' => ['role' => 'assistant', 'content' => $content, 'tool_calls' => $calls],
        ]]]);
    }

    /** Install the documented files in an isolated configuration root and replace local secrets for this load only. */
    private function example(): Catalog
    {
        $root = TemporaryDirectory::path();
        $files = new Filesystem();
        $environment = $_ENV;
        try {
            foreach (['assistant.yaml', 'assistant.md'] as $name) {
                $files->copy(__DIR__ . '/../../docs/examples/' . $name, $root . '/asterism/' . $name);
            }
            $_ENV['ASTERISM_MODEL_KEY'] = 'fixture-model-secret';
            $_ENV['ASTERISM_ALEX_HASH'] = hash('sha256', 'fixture-bearer');
            $config = (new ConfigLoader(new YamlFiles($root, new ArrayAdapter()), 'asterism/assistant.yaml'))->load();
        } finally {
            $_ENV = $environment;
            $files->remove($root);
        }

        return new Catalog($config->principal('local-alex'), $config, self::getContainer()->get(Discovery::class));
    }
}
