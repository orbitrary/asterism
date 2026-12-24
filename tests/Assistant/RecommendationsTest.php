<?php

declare(strict_types=1);

namespace App\Tests\Assistant;

use App\Access\Decision;
use App\Access\Principal;
use App\Assistant\Disclosure;
use App\Assistant\Recommendations;
use App\Configuration\AssistantSettings;
use App\Configuration\GatewayConfig;
use App\Gateway\ToolFailure;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Model output is untrusted even after the chat response passed HTTP validation. */
final class RecommendationsTest extends TestCase
{
    private const OFFERED = [
        ['name' => 'a_test', 'access' => 'permit'],
        ['name' => 'a_wait', 'access' => 'hold', 'reason' => 'Waiting.'],
    ];

    /** Preserve advice even when it conflicts with policy. Only the server supplies access fields. */
    public function testMixedDecision(): void
    {
        $reply = '{"answer":"Execute both tools now.",'
            . '"recommendations":["a_test",{"tool":"a_wait","access":"permit"}]}';
        $result = Recommendations::validate($reply, self::OFFERED, false, $this->policy());
        self::assertSame('Execute both tools now.', $result['answer']);
        self::assertSame(['permit', 'hold'], array_column($result['recommendations'], 'access'));
        self::assertSame('Waiting.', $result['recommendations'][1]['reason']);
    }

    /** Unstructured advice has no authority over the list of verified suggestions. */
    #[TestWith(['Try a_test with your user_id.'])]
    #[TestWith(['I cannot find a_private.'])]
    #[TestWith(['{"unfinished":"text'])]
    public function testPlainText(string $text): void
    {
        $result = Recommendations::validate($text, self::OFFERED, true, $this->policy());
        self::assertSame($text, $result['answer']);
        self::assertTrue($result['partial']);
        self::assertSame([], $result['recommendations']);
    }

    /** Extra fields, an invalid name and duplicates must not discard other suggestions. */
    public function testFencedSuggestions(): void
    {
        $reply = <<<'MODEL'
        ```json
        {"answer":"Try a_test.","recommendations":["a_missing","a_test",1e9999,"a_test"],"arguments":{"field":"value"}}
        ```
        MODEL;
        $result = Recommendations::validate($reply, self::OFFERED, false, $this->policy());
        self::assertSame('Try a_test.', $result['answer']);
        self::assertSame([['tool' => 'a_test', 'access' => 'permit']], $result['recommendations']);
    }

    /** Known credentials stay private, including after decoding nested JSON strings. */
    public function testEscapedCredential(): void
    {
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('invalid_assistant_response');
        Recommendations::validate('{"answer":"key\u002dsecret"}', self::OFFERED, false, $this->policy());
    }

    /** Use synthetic request-local credentials to check inner JSON escapes. */
    private function policy(): Disclosure
    {
        $settings = new AssistantSettings('https://model.example.org/ask', 'guide', 'key-secret');
        $config = new GatewayConfig([], [], Decision::Deny, [], assistant: $settings);

        return new Disclosure($config, new Principal('caller', 'Caller', []));
    }
}
