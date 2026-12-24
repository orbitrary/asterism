<?php

declare(strict_types=1);

namespace App\Credentials;

use App\Gateway\Deadline;
use App\Gateway\ToolFailure;
use App\Identity\ProviderHttp;
use GuzzleHttp\Client;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\GenericProvider;
use Psr\Http\Message\ResponseInterface;

/**
 * Exchange only the IdP access token at the operator-pinned authorization server.
 *
 * @phpstan-import-type Exchange from \App\Configuration\SecuritySettings
 */
final readonly class TokenExchange
{
    public function __construct(private ProviderHttp $http)
    {
    }

    /**
     * Only an unsupported grant permits another provider. A refusal terminates resolution.
     *
     * @param Exchange $config
     */
    public function request(
        #[\SensitiveParameter] array $config,
        #[\SensitiveParameter] string $subject,
        string $audience,
        ?Deadline $deadline = null,
    ): ?string {
        $status = null;
        $options = $this->http->client->getConfig();
        $options['timeout'] = min($options['timeout'], $deadline?->remaining() ?? 6);
        $options['http_errors'] = false;
        // Allow exactly the OAuth error status in addition to a successful token response.
        $options['on_headers'] = static function (ResponseInterface $response) use (&$status): void {
            $status = $response->getStatusCode();
            if (
                !in_array($status, [200, 400], true) || $response->getBody()->getSize() > 65536
                || (int) $response->getHeaderLine('Content-Length') > 65536
            ) {
                throw new ToolFailure('exchange_failed');
            }
        };
        try {
            $provider = $this->provider($config, new Client($options));
            $result = $provider->getAccessToken(new ExchangeGrant(), [
                'audience' => $audience, 'subject_token' => $subject,
                'subject_token_type' => ExchangeGrant::ACCESS, 'requested_token_type' => ExchangeGrant::ACCESS,
            ]);
            $fields = $result->getValues();
            if (
                200 === $status && ExchangeGrant::ACCESS === ($fields['issued_token_type'] ?? null)
                && 'bearer' === strtolower($fields['token_type'] ?? '')
                && ($result->getExpires() ?? PHP_INT_MAX) > time()
                && !hash_equals($subject, $result->getToken())
            ) {
                return $result->getToken();
            }
        } catch (IdentityProviderException $error) {
            if (400 === $status && 'unsupported_grant_type' === ($error->getResponseBody()['error'] ?? null)) {
                return null;
            }
        } catch (\Throwable) {
            // HTTP and provider exceptions can carry authorization data.
        }

        throw new ToolFailure('exchange_failed', 502);
    }

    /**
     * This client only uses the token endpoint. No browser redirects or identity lookups.
     *
     * @param Exchange $config
     */
    private function provider(#[\SensitiveParameter] array $config, Client $http): GenericProvider
    {
        return new GenericProvider([
            'clientId' => $config['client_id'], 'clientSecret' => $config['client_secret'],
            'urlAccessToken' => $config['endpoint'], 'urlAuthorize' => $config['endpoint'],
            'urlResourceOwnerDetails' => $config['endpoint'],
        ], ['httpClient' => $http]);
    }
}
