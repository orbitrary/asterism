<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Offline protocol fixtures. Every unrecognized request fails the test. */
final class Upstreams
{
    public int $requests = 0;
    public ?string $clientName = null;
    public ?string $clientVersion = null;
    public bool $largeCatalog = false;
    public bool $failSecondPage = false;
    public ?int $callRejection = null;
    public ?\Closure $onRequest = null;

    public function __construct(private ClockInterface $clock)
    {
    }

    /** Serve only synthetic endpoints on reserved example domains. */
    public function client(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            ++$this->requests;
            if ($this->onRequest) {
                ($this->onRequest)($options);
            }

            return match ($method . ' ' . $url) {
                'POST https://git.example.org/mcp' => $this->mcp(
                    json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR),
                ),
                'GET https://weather.example.org/openapi.json' => new JsonMockResponse([
                    'openapi' => '3.0.3',
                    'info' => ['title' => 'Weather', 'version' => '1'],
                    'paths' => ['/forecast' => ['get' => [
                        'operationId' => 'forecast',
                        'responses' => ['200' => ['description' => 'Forecast']],
                    ]]],
                ]),
                'GET https://weather.example.org/forecast' => new JsonMockResponse(['temperature' => 12]),
                'GET https://id.example.org/userinfo' => new JsonMockResponse([
                    'sub' => 'alex',
                    'groups' => ['developers'],
                    'updated_at' => $this->clock->now()->getTimestamp(),
                ]),
                default => throw new \LogicException('Unexpected fixture request.'),
            };
        });
    }

    /**
     * Send two pages so a client cannot assume a complete first page.
     *
     * @param array{method: string, id?: string|int, params?: array<string, mixed>} $request
     */
    private function mcp(array $request): MockResponse
    {
        if ('initialize' === $request['method']) {
            $this->clientName = $request['params']['clientInfo']['name'];
            $this->clientVersion = $request['params']['clientInfo']['version'];
        }
        if ('notifications/initialized' === $request['method']) {
            return new MockResponse('', ['http_code' => 202]);
        }

        if ('tools/call' === $request['method'] && null !== $this->callRejection) {
            return new MockResponse('private diagnostic 401', ['http_code' => $this->callRejection]);
        }
        $last = 'second' === ($request['params']['cursor'] ?? null);
        if ($last && $this->failSecondPage) {
            return new MockResponse('Unavailable', ['http_code' => 503]);
        }
        if ($this->largeCatalog && 'tools/list' === $request['method']) {
            $tools = array_map(static fn (int $id) => [
                'name' => 'item_' . $id,
                'inputSchema' => ['type' => 'object'],
            ], range(1, 1001));

            return new JsonMockResponse(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => ['tools' => $tools]]);
        }
        $result = match ($request['method']) {
            'initialize' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => 'fixture', 'version' => '1'],
            ],
            'tools/list' => ['tools' => [[
                'name' => $last ? 'create_issue' : 'list_issues',
                'inputSchema' => ['type' => 'object'],
            ]]] + ($last ? [] : ['nextCursor' => 'second']),
            'tools/call' => ['content' => [['type' => 'text', 'text' => 'Done']]],
            default => throw new \LogicException('Unexpected fixture method.'),
        };

        return new JsonMockResponse(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result]);
    }
}
