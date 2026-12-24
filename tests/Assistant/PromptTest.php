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
use App\Catalog\Operation;
use App\Configuration\AssistantSettings;
use App\Configuration\GatewayConfig;
use App\Discovery\Discovery;
use App\Gateway\ToolFailure;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Check the bytes that leave the application, including JSON escaping and policy filters.
 *
 * @phpstan-import-type CatalogData from Assistant
 */
final class PromptTest extends KernelTestCase
{
    private MockHttpClient $http;
    private Assistant $assistant;
    private string $body = '';
    /** @var CatalogData */
    private array $payload;

    protected function setUp(): void
    {
        $this->http = new MockHttpClient($this->reply(...));
        $this->assistant = new Assistant(new ModelClient($this->http));
    }

    /** The model sees the contract and every structured recommendation retains the local approval requirement. */
    public function testConfirmation(): void
    {
        $catalog = $this->catalog([$this->operation('wt_publish', access: Decision::Confirm)]);
        $result = $this->assistant->ask($catalog, 'Can I publish?');
        $entry = $this->payload['tools'][0];
        self::assertSame('confirm', $entry['access']);
        self::assertSame(['type' => 'object'], $entry['inputSchema']);
        self::assertStringContainsString('confirmation', $entry['reason']);
        self::assertSame('confirm', $result['recommendations'][0]['access']);
        self::assertSame($entry['reason'], $result['recommendations'][0]['reason']);
    }

    /** Exact spelling has priority over a permitted operation with the same case-insensitive name. */
    public function testCaseSensitiveDenial(): void
    {
        $pair = [$this->operation('wt_Forecast'), $this->operation('wt_forecast', access: Decision::Deny)];
        $result = $this->assistant->ask($this->catalog($pair, limit: 1), 'May I use wt_forecast?');
        self::assertSame('wt_forecast', $result['recommendations'][0]['tool']);
        self::assertSame('deny', $result['recommendations'][0]['access']);
        self::assertSame('Use this tool.', $result['answer']);
        self::assertNotEmpty($result['recommendations'][0]['reason']);
    }

    /** Include a smaller complete contract even if the first one cannot fit the remaining bytes. */
    public function testByteBudget(): void
    {
        $large = $this->operation('wt_large', str_repeat('"ä\\', 1000));
        $small = $this->operation('wt_small', str_repeat('ä', 800));
        $result = $this->assistant->ask($this->catalog([$large, $small], limit: 32), 'Try wt_large.');
        self::assertTrue($result['partial']);
        self::assertLessThanOrEqual(4096, strlen($this->body));
        self::assertSame(['wt_small'], array_column($this->payload['tools'], 'name'));
        self::assertSame($small->description, $this->payload['tools'][0]['description']);
        self::assertSame(1, $this->http->getRequestsCount());
    }

    /** A full request cannot silently omit the one tool that outside knowledge might identify. */
    public function testRejectIncompleteCatalog(): void
    {
        $small = $this->operation('wt_small');
        $large = $this->operation('wt_large', str_repeat('ä', 3000));
        $this->reject($this->catalog([$small, $large]), 'Try wt_small.', 'assistant_prompt_too_large');
    }

    /** Unchanged catalogs yield the same prefix across questions and service file reorderings. */
    public function testCatalogOrder(): void
    {
        $tools = [$this->operation('wt_second'), $this->operation('wt_first')];
        $this->assistant->ask($this->catalog($tools), 'Try wt_second.');
        $first = $this->payload;
        $this->assistant->ask($this->catalog(array_reverse($tools)), 'Try wt_first.');
        self::assertSame($first, $this->payload);
        self::assertSame(['wt_first', 'wt_second'], array_column($this->payload['tools'], 'name'));
    }

    /** Preserve nested input types, including property names that also occur as schema keywords. */
    public function testSafeProjection(): void
    {
        $item = (object) ['type' => 'string', 'default' => 'sensitive-default', 'minLength' => 1];
        $field = (object) ['type' => 'array', 'items' => $item];
        $op = $this->operation('wt_test', schema: ['type' => 'object', 'properties' => (object) ['default' => $field]]);
        $result = $this->assistant->ask($this->catalog([$op]), 'Which tool?');
        self::assertFalse($result['partial']);
        self::assertSame(['design', 'engineering'], $this->payload['groups']);
        self::assertSame(
            ['type' => 'string', 'minLength' => 1],
            $this->payload['tools'][0]['inputSchema']['properties']['default']['items']
        );
        self::assertSame('sensitive-default', $item->default);
        foreach (['fixture-', 'sensitive-default', 'private', '007', '1007', 'example.org', 'POST'] as $value) {
            self::assertStringNotContainsString($value, $this->body);
        }
    }

    /** Reject a known private value anywhere in approved data before contacting the model. */
    #[TestWith(['fixture-subject', '', ''])]
    #[TestWith(['', 'fixture-claim', ''])]
    #[TestWith(['', '', 'fixture-model'])]
    #[TestWith(['', '', 'fixture-service'])]
    public function testSecretGuard(string $question, string $context, string $description): void
    {
        $catalog = $this->catalog([$this->operation('wt_find', 'Find ' . $description)], $context);
        $this->reject($catalog, 'Check ' . $question, 'unsafe_assistant_input');
    }

    /** Neither operator context nor an individual tool can force a truncated or over-budget request. */
    public function testNothingFits(): void
    {
        $large = str_repeat('ü', 2049);
        $this->reject($this->catalog([], $large), 'Question', 'assistant_prompt_too_large');
        $this->reject($this->catalog([$this->operation('wt_big', $large)]), 'Question', 'assistant_prompt_too_large');
    }

    /** Check failures without recording the sensitive input in an exception message. */
    private function reject(Catalog $catalog, string $question, string $code): void
    {
        try {
            $this->assistant->ask($catalog, $question);
            self::fail('Expected the request to be rejected locally.');
        } catch (ToolFailure $error) {
            self::assertSame($code, $error->getMessage());
            self::assertSame(0, $this->http->getRequestsCount());
        }
    }

    /**
     * Use a static service to isolate the assistant from upstream discovery.
     *
     * @param list<Operation> $tools
     */
    private function catalog(array $tools, string $context = '', ?int $limit = null): Catalog
    {
        $settings = new AssistantSettings(
            'https://model.example.org/ask',
            'guide',
            'fixture-model',
            ['007' => 'engineering', '1007' => 'engineering', 'private-design' => 'design'],
            ['wt_forecast' => 'Weather'],
            $context,
            4096,
            $limit
        );
        $service = new Connection(
            'weather',
            'Weather',
            'wt',
            'https://weather.example.org',
            new Policy(),
            array_column($tools, null, 'name'),
            'fixture-service'
        );
        $config = new GatewayConfig(
            [],
            ['weather' => $service],
            Decision::Permit,
            ['private-help'],
            assistant: $settings
        );
        $principal = new Principal(
            'private-id',
            'private-name',
            ['1007', '007', 'private-design', 'private-group'],
            'private-issuer',
            ['private-token' => 'fixture-claim'],
            'fixture-subject'
        );

        return new Catalog($principal, $config, self::getContainer()->get(Discovery::class));
    }

    /**
     * Include a private mapping that must never appear in chat messages.
     *
     * @param array<string, mixed> $schema
     */
    private function operation(
        string $name,
        string $text = 'Forecast',
        Decision $access = Decision::Permit,
        array $schema = ['type' => 'object']
    ): Operation {
        return new Operation($name, $text, $schema, new Policy($access), 'private-operation', 'POST', '/private');
    }

    /**
     * Recommend the first supplied candidate, regardless of permission.
     *
     * @param array{body: string, ...} $options
     */
    private function reply(string $method, string $url, array $options): JsonMockResponse
    {
        $this->body = $options['body'];
        $request = json_decode($this->body, true, flags: JSON_THROW_ON_ERROR);
        $this->payload = json_decode($request['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
        $output = ['answer' => 'Use this tool.', 'recommendations' => [$this->payload['tools'][0]['name']]];

        return new JsonMockResponse(['choices' => [[
            'finish_reason' => 'stop',
            'message' => ['role' => 'assistant', 'content' => json_encode($output, JSON_THROW_ON_ERROR)],
        ]]]);
    }
}
