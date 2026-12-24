<?php

declare(strict_types=1);

namespace App\Logging;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Correlate tool, discovery and assistant requests without forwarding client headers. */
final class UpstreamClient implements HttpClientInterface
{
    use DecoratorTrait;

    public function __construct(
        #[Autowire(service: 'asterism.upstream_client')] HttpClientInterface $client,
        private readonly RequestId $requests,
    ) {
        $this->client = $client;
    }

    /**
     * A configured custom credential header takes precedence, regardless of its casing.
     *
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, #[\SensitiveParameter] array $options = []): ResponseInterface
    {
        $id = $this->requests->current();
        if (null !== $id && !isset(array_change_key_case($options['headers'] ?? [])['x-request-id'])) {
            $options['headers'][RequestId::HEADER] = $id;
        }

        return $this->client->request($method, $url, $options);
    }
}
