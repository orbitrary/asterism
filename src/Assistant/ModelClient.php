<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Configuration\AssistantSettings;
use App\Credentials\CredentialPlan;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;
use App\Logging\UpstreamClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Send a single chat completion to the configured endpoint. The caller validates the recommendation. */
final readonly class ModelClient
{
    private const MAX_RESPONSE_BYTES = 65_536;

    public function __construct(
        #[Autowire(service: UpstreamClient::class)] private HttpClientInterface $client,
    ) {
    }

    /** Preserve the encoded prompt exactly. Redirects and retries could disclose or replay it. */
    public function complete(
        #[\SensitiveParameter] AssistantSettings $settings,
        #[\SensitiveParameter] string $body,
        Deadline $deadline,
    ): string {
        if (strlen($body) > $settings->maxPromptBytes) {
            throw new ToolFailure('assistant_prompt_too_large', 413);
        }
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json'];
        if (null !== $settings->apiKey) {
            $headers['Authorization'] = 'Bearer ' . $settings->apiKey;
        }
        $seconds = $deadline->remaining();
        try {
            $response = $this->client->request('POST', $settings->endpoint, [
                'headers' => $headers, 'body' => $body, 'buffer' => false,
                'timeout' => $seconds, 'max_duration' => $seconds, 'max_redirects' => 0,
            ]);
            $json = $this->read($response);

            return $this->content($json, $settings);
        } catch (ExceptionInterface) {
            throw new ToolFailure('assistant_unavailable', 502);
        } catch (\JsonException) {
            throw new ToolFailure('invalid_assistant_response', 502);
        }
    }

    /** Stop on the first excess decoded byte even if the response omits Content-Length. */
    private function read(#[\SensitiveParameter] ResponseInterface $response): string
    {
        if (200 !== $response->getStatusCode()) {
            $response->cancel();
            throw new ToolFailure('assistant_unavailable', 502);
        }
        $json = '';
        foreach ($this->client->stream($response) as $chunk) {
            $bytes = $chunk->getContent();
            if (strlen($json) + strlen($bytes) > self::MAX_RESPONSE_BYTES) {
                $response->cancel();
                throw new ToolFailure('invalid_assistant_response', 502);
            }
            $json .= $bytes;
        }

        return $json;
    }

    /** Accept one completed response. Only the configured response function may replace plain text. */
    private function content(
        #[\SensitiveParameter] string $json,
        #[\SensitiveParameter] AssistantSettings $settings,
    ): string {
        $reply = json_decode($json, depth: 32, flags: JSON_THROW_ON_ERROR);
        $choices = $reply->choices ?? null;
        if (!is_array($choices) || 1 !== count($choices)) {
            throw new ToolFailure('invalid_assistant_response', 502);
        }
        $choice = $choices[0];
        $message = $choice->message ?? null;
        foreach ([$reply, $choice, $message] as $part) {
            if (
                !$part instanceof \stdClass || isset($part->error) || isset($part->refusal)
                || isset($part->delta) || isset($part->function_call)
                || ($part !== $message && [] !== ($part->tool_calls ?? []))
            ) {
                throw new ToolFailure('invalid_assistant_response', 502);
            }
        }
        if (
            (property_exists($choice, 'index') && 0 !== $choice->index)
            || 'assistant' !== ($message->role ?? null)
        ) {
            throw new ToolFailure('invalid_assistant_response', 502);
        }
        if (null !== ($key = $settings->apiKey)) {
            $normalized = json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (CredentialPlan::echoed($normalized, [$key])) {
                throw new ToolFailure('invalid_assistant_response', 502);
            }
        }

        if ($settings->inlineTool && 'tool_calls' === ($choice->finish_reason ?? null)) {
            return InlineAdvice::arguments($message);
        }
        if (
            'stop' !== ($choice->finish_reason ?? null) || [] !== ($message->tool_calls ?? [])
            || !is_string($message->content ?? null) || !preg_match('/[^\s\p{C}]/u', $message->content)
        ) {
            throw new ToolFailure('invalid_assistant_response', 502);
        }

        return $message->content;
    }
}
