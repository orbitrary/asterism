<?php

declare(strict_types=1);

namespace App\Identity;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The League client and metadata requests share one bounded, redirect-free HTTPS transport.
 *
 * @phpstan-type Handler callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed>
 */
final readonly class ProviderHttp
{
    private const MAX_BYTES = 1_048_576;
    public Client $client;

    /**
     * Keep the client independent of application profilers and request logging.
     *
     * @param HandlerStack<Handler>|null $handler
     */
    public function __construct(?HandlerStack $handler = null)
    {
        $this->client = new Client([
            'handler' => $handler ?? HandlerStack::create(),
            'allow_redirects' => false,
            'connect_timeout' => 3,
            'timeout' => 6,
            'decode_content' => false,
            'headers' => ['Accept' => 'application/json'],
            // League can parse provider error bodies, so refuse non-success codes before parsing.
            'on_headers' => static function (ResponseInterface $response): void {
                if (
                    200 !== $response->getStatusCode()
                    || (int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES
                    || $response->getBody()->getSize() > self::MAX_BYTES
                ) {
                    throw new IdentityFailure();
                }
            },
            // Bound transfers even when the provider omits Content-Length.
            'progress' => static function ($total, $received): void {
                if ($received > self::MAX_BYTES) {
                    throw new IdentityFailure();
                }
            },
        ]);
    }

    /** Validate URLs before attaching credentials or returning a redirect to the browser. */
    public static function origin(string $url): string
    {
        if (
            !filter_var($url, FILTER_VALIDATE_URL)
            || !str_starts_with($url, 'https://')
            || strpbrk($url, "@?#\\") !== false
        ) {
            throw new IdentityFailure();
        }
        $uri = new Uri($url);
        if ('' === $uri->getHost() || '' !== $uri->getUserInfo()) {
            throw new IdentityFailure();
        }

        return 'https://' . $uri->getAuthority();
    }

    /**
     * Read a single JSON object. Reject ambiguous arrays and retain nested object types.
     *
     * @return array<string, mixed>
     */
    public function read(string $url, #[\SensitiveParameter] ?string $token = null): array
    {
        self::origin($url);
        $headers = null === $token ? [] : ['Authorization' => 'Bearer ' . $token];
        $response = $this->client->request('GET', $url, ['headers' => $headers]);
        $document = json_decode((string) $response->getBody(), false, 32, JSON_THROW_ON_ERROR);
        if (!$document instanceof \stdClass || property_exists($document, 'error')) {
            throw new IdentityFailure();
        }

        return (array) $document;
    }
}
