<?php

declare(strict_types=1);

namespace App\Tests\Assistant;

use App\Assistant\ModelClient;
use App\Configuration\AssistantSettings;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Check the assistant's HTTP boundary without a model server or real secrets. */
final class ModelClientTest extends TestCase
{
    private const URL = 'https://model.example.org/v1/chat/completions';
    private const KEY = 'synthetic/key+only=';
    private const PROMPT = '{"model":"fixture", "messages":[{"role":"user","content":"Which tool?"}]}';
    private const MESSAGE = ['role' => 'assistant', 'content' => '  Example text  '];
    private const CHOICE = ['index' => 0, 'finish_reason' => 'stop', 'message' => self::MESSAGE];

    /** Preserve both the encoded prompt and the raw answer, including surrounding whitespace. */
    public function testOneBoundedRequest(): void
    {
        $response = new JsonMockResponse(['choices' => [self::CHOICE]]);
        $http = new MockHttpClient($response);
        $clock = new MockClock();
        $deadline = new Deadline($clock, error: 'assistant_timeout');
        $clock->sleep(28.5);
        $answer = (new ModelClient($http))->complete($this->settings(), self::PROMPT, $deadline);
        self::assertSame(self::MESSAGE['content'], $answer);
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame(self::URL, $response->getRequestUrl());
        $options = $response->getRequestOptions();
        self::assertSame(self::PROMPT, $options['body']);
        self::assertContains('Accept: application/json', $options['headers']);
        self::assertContains('Content-Type: application/json', $options['headers']);
        self::assertContains('Authorization: Bearer ' . self::KEY, $options['headers']);
        self::assertSame(0, $options['max_redirects']);
        self::assertSame(1.5, $options['max_duration']);
        self::assertSame(1.5, $options['timeout']);
        self::assertFalse($options['buffer']);
    }

    /** An unkeyed model can receive an exact-limit prompt and return an exact-limit document. */
    public function testNoBearerAndByteLimits(): void
    {
        $message = ['function_call' => null, 'tool_calls' => [], 'refusal' => null] + self::MESSAGE;
        $json = json_encode(['choices' => [['message' => $message, 'finish_reason' => 'stop']]], JSON_THROW_ON_ERROR);
        $response = new MockResponse([$json, str_repeat(' ', 65536 - strlen($json))]);
        $model = new ModelClient(new MockHttpClient($response));
        $settings = new AssistantSettings(self::URL, 'fixture');
        $body = str_pad(self::PROMPT, $settings->maxPromptBytes);
        self::assertSame(self::MESSAGE['content'], $model->complete($settings, $body, new Deadline()));
        self::assertArrayNotHasKey('authorization', $response->getRequestOptions()['normalized_headers']);
    }

    /** Never transmit an oversized prompt, including one over budget by a single byte. */
    public function testPromptBudget(): void
    {
        $http = new MockHttpClient();
        $settings = new AssistantSettings(self::URL, 'fixture', maxPromptBytes: 4096);
        try {
            (new ModelClient($http))->complete(
                $settings,
                str_pad(self::PROMPT, $settings->maxPromptBytes + 1),
                new Deadline()
            );
            self::fail('Expected rejection before transport.');
        } catch (ToolFailure $error) {
            self::assertSame(413, $error->status);
            self::assertSame('assistant_prompt_too_large', $error->getMessage());
            self::assertSame(0, $http->getRequestsCount());
        }
    }

    /** A spent deadline remains the caller's timeout and cannot start another HTTP request. */
    public function testExpiredDeadline(): void
    {
        $clock = new MockClock();
        $deadline = new Deadline($clock, error: 'assistant_timeout');
        $clock->sleep(31);
        $http = new MockHttpClient();
        try {
            (new ModelClient($http))->complete($this->settings(), self::PROMPT, $deadline);
            self::fail('Expected timeout.');
        } catch (ToolFailure $error) {
            self::assertSame(504, $error->status);
            self::assertSame('assistant_timeout', $error->getMessage());
            self::assertSame(0, $http->getRequestsCount());
        }
    }

    /** No second request can follow a redirect or replay a rejected prompt. */
    public function testUnavailable(): void
    {
        foreach ([201, 206, 307, 401, 429, 503] as $status) {
            $response = new JsonMockResponse(['choices' => [self::CHOICE]], [
                'http_code' => $status, 'response_headers' => ['Location: https://other.example.org/'],
            ]);
            $this->assertFailure($response, 'assistant_unavailable');
        }
        $this->assertFailure(new MockResponse('', ['error' => 'private ' . self::KEY]), 'assistant_unavailable');
        $this->assertFailure(
            new MockResponse(['partial', new TransportException('private ' . self::KEY)]),
            'assistant_unavailable'
        );
        $this->assertFailure(new MockResponse(['']), 'assistant_unavailable');
    }

    /** Stop before the next chunk and never return a partially received reply. */
    public function testOversize(): void
    {
        $this->assertFailure(new MockResponse([
            str_repeat(' ', 65536),
            'x',
            new TransportException('unexpected read')
        ]));
    }

    /** Reject ambiguous, incomplete, non-textual or unsafe provider envelopes. */
    #[DataProvider('badResponses')]
    public function testMalformed(string $body): void
    {
        $this->assertFailure(new MockResponse($body));
    }

    /** @return iterable<string, array{string}> */
    public static function badResponses(): iterable
    {
        yield 'invalid JSON' => ['{"choices":'];
        yield 'missing choices' => ['{}'];
        yield 'no choices' => ['{"choices":[]}'];
        yield 'multiple choices' => [json_encode(['choices' => [self::CHOICE, self::CHOICE]])];
        yield 'numeric object keys' => [json_encode(['choices' => (object) [self::CHOICE]])];
        yield 'key in metadata' => [json_encode(['model' => self::KEY, 'choices' => [self::CHOICE]])];
        yield 'provider tool calls' => [json_encode(['tool_calls' => [['id' => 1]], 'choices' => [self::CHOICE]])];
        yield 'provider error' => [json_encode(['error' => 'private', 'choices' => [self::CHOICE]])];
        foreach (
            [
                'unexpected index' => ['index' => 1], 'truncated' => ['finish_reason' => 'length'],
                'missing termination' => ['finish_reason' => null], 'function' => ['finish_reason' => 'function_call'],
                'unexpected function' => ['function_call' => ['name' => 'other']],
                'delta' => ['delta' => self::MESSAGE], 'empty message' => ['message' => null],
            ] as $case => $change
        ) {
            yield $case => [json_encode(['choices' => [$change + self::CHOICE]])];
        }
        foreach (
            [
                'message error' => ['error' => 'private'],
                'wrong role' => ['role' => 'user'], 'whitespace' => ['content' => " \n\t\u{00a0}"],
                'missing text' => ['content' => null], 'structured' => ['content' => ['text']],
                'function call' => ['function_call' => ['name' => 'run']], 'refusal' => ['refusal' => 'blocked'],
                'tool calls' => ['tool_calls' => [['type' => 'function']]],
                'escaped key' => ['content' => 'Bearer ' . self::KEY],
            ] as $case => $change
        ) {
            yield $case => [json_encode(['choices' => [['message' => $change + self::MESSAGE] + self::CHOICE]])];
        }
    }

    /** Failure payloads must be public codes without any exception from the HTTP client. */
    private function assertFailure(MockResponse $response, string $reason = 'invalid_assistant_response'): void
    {
        $http = new MockHttpClient($response);
        try {
            (new ModelClient($http))->complete($this->settings(), self::PROMPT, new Deadline());
            self::fail('Expected model failure.');
        } catch (ToolFailure $error) {
            self::assertSame(502, $error->status);
            self::assertSame(['error' => $reason], $error->payload());
            self::assertNull($error->getPrevious());
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    /** Synthetic operator settings with a bearer key that JSON can escape. */
    private function settings(): AssistantSettings
    {
        return new AssistantSettings(self::URL, 'fixture', self::KEY);
    }
}
