<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Catalog\Connection;
use App\Gateway\Deadline;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** The MCP SDK reuses one PSR-18 client for the handshake, every page and session cleanup. */
final class McpHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    public function __construct(
        HttpClientInterface $client,
        private readonly ?Deadline $deadline,
        private readonly Connection $service,
    ) {
        $this->client = $client;
    }

    /**
     * Recalculate the time left before each HTTP request, including requests made by the SDK.
     *
     * @param array<string, mixed> $options Symfony HTTP client request options.
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $options['max_duration'] = $this->deadline?->remaining() ?? 10;
        $options['timeout'] = min(5, $options['max_duration']);
        $options['max_redirects'] = 0;

        $response = $this->client->request($method, $url, $options);
        // The SDK maps 401 and 403 to the same exception without a status code.
        if (401 === $response->getStatusCode()) {
            $response->cancel();
            throw $this->service->rejection(401, 'upstream_failure');
        }

        return $response;
    }
}
