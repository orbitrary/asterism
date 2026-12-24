<?php

declare(strict_types=1);

namespace App\Gateway;

use App\Catalog\Entry;
use App\Catalog\Operation;
use App\Logging\UpstreamClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Execute fixed HTTPS mappings without forwarding client headers, redirects or retries. */
final readonly class HttpExecutor
{
    private const MAX_BYTES = 1_048_576;

    public function __construct(
        #[Autowire(service: UpstreamClient::class)] private HttpClientInterface $client,
    ) {
    }

    /**
     * Send validated arguments once and return only a successful JSON response.
     *
     * @return array{result: mixed}
     */
    public function execute(Entry $entry, \stdClass $arguments, ?Deadline $deadline = null): array
    {
        $service = $entry->service;
        $options = [
            'max_redirects' => 0, 'max_duration' => $deadline?->remaining() ?? 10,
            'timeout' => 5, 'buffer' => false,
        ];
        $options['headers'] = $service->headers();

        try {
            $tool = $entry->operation;
            $path = $tool->mapping?->target($tool->path, $arguments) ?? $tool->path;
            $options = array_replace_recursive($options, $this->parameters($tool, $arguments));
            $response = $this->client->request($tool->method, rtrim($service->server, '/') . $path, $options);
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                $response->cancel();
                throw $service->rejection($status, 'upstream_rejected');
            }
            $body = $this->read($response);
            $result = '' === $body ? null : json_decode($body, depth: 64, flags: JSON_THROW_ON_ERROR);

            return $service->response($result);
        } catch (ExceptionInterface | \JsonException) {
            throw new ToolFailure('upstream_failure', 502);
        }
    }

    /**
     * Declared HTTP tools pass through the full input. Imported operations map each location separately.
     *
     * @return array{query?: array<array-key, mixed>, json?: \stdClass, body?: string, headers?: array<string, string>}
     */
    private function parameters(Operation $tool, \stdClass $arguments): array
    {
        if (null === $tool->mapping) {
            return 'GET' === $tool->method ? ['query' => (array) $arguments] : ['json' => $arguments];
        }

        // Prefer JSON when the API also serves other formats. Keep vendor-specific JSON types available.
        $options = ['headers' => ['Accept' => 'application/json, */*;q=0.1']];
        if ($tool->mapping->hasBody && property_exists($arguments, 'body')) {
            // The HttpClient json option treats a null value as an omitted request body.
            $options['body'] = json_encode($arguments->body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $options['headers']['Content-Type'] = 'application/json';
        }

        return $options;
    }

    /** Bound decompressed bytes even when no content length is available. */
    private function read(ResponseInterface $response): string
    {
        $body = '';
        foreach ($this->client->stream($response) as $chunk) {
            $body .= $chunk->getContent();
            if (strlen($body) > self::MAX_BYTES) {
                $response->cancel();
                throw new ToolFailure('response_too_large', 502);
            }
        }

        return $body;
    }
}
