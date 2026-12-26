<?php

declare(strict_types=1);

namespace App\Credentials;

use App\Access\Principal;
use App\Catalog\Connection;
use App\Configuration\SecuritySettings;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;

/** Resolve execution credentials once per request. No upstream failure can trigger another attempt. */
final readonly class Resolver
{
    public function __construct(private PersonalTokens $personal, private TokenExchange $exchange)
    {
    }

    /** The configured account is available only through an explicit service provider. */
    public function resolve(
        Connection $service,
        Principal $caller,
        SecuritySettings $settings,
        ?Deadline $deadline = null,
    ): Connection {
        if (!$service->auth) {
            return $service;
        }
        foreach ($service->auth->providers as $provider) {
            $value = match ($provider->type) {
                'service' => $service->credential,
                'claim' => $caller->claims[$provider->claim] ?? null,
                'personal' => $this->personal->get($caller, $service),
                'exchange' => null === $caller->subjectToken ? null : $this->exchange->request(
                    $settings->exchange,
                    $caller->subjectToken, $provider->audience, $deadline,
                ),
                default => throw new ToolFailure('credentials_unavailable', 503),
            };
            if (null !== $value) {
                if ($value === $caller->subjectToken) {
                    throw new ToolFailure('invalid_upstream_credential');
                }

                return $service->resolved($value);
            }
        }
        $details = $service->auth->personal() ? ['service' => $service->id, 'action' => 'credential_start'] : [];

        throw new ToolFailure('credentials_required', 403, $details);
    }
}
