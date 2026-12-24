<?php

declare(strict_types=1);

namespace App\Diagnostics;

use App\Catalog\Catalog;
use App\Catalog\Operation;
use App\Configuration\GatewayConfig;
use App\Credentials\Resolver;
use App\Discovery\Discovery;
use App\Gateway\Deadline;
use App\Identity\LdapLogin;
use App\Identity\OpenId;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Opt-in checks use configured targets only. The command suppresses all backend error details. */
final readonly class RemoteChecks
{
    public function __construct(
        #[Autowire(service: 'asterism.upstream_client')] private HttpClientInterface $http,
        private Discovery $discovery,
        private Resolver $resolver,
        private OpenId $oidc,
        private LdapLogin $ldap,
    ) {
    }

    /** Check whether the operator-selected service responds without sending its credentials. */
    public function connectivity(GatewayConfig $config, string $id, string $user): bool
    {
        $catalog = new Catalog($config->principal($user), $config, $this->discovery);
        $server = $catalog->service($id)->server;

        return null !== $server && $this->reachable($server);
    }

    /** Probe metadata, the configured directory reader or explicit OAuth endpoints. */
    public function provider(GatewayConfig $config): bool
    {
        $provider = $config->security->provider;
        if (!$provider) {
            return false;
        }
        if ('oidc' === $provider['type']) {
            $this->oidc->checkMetadata($provider);
        } elseif ('ldap' === $provider['type']) {
            $this->ldap->checkBind($provider);
        } else {
            foreach (['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint'] as $name) {
                if (!$this->reachable($provider[$name])) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Test a complete fresh listing without publishing a snapshot or executing any tool. */
    public function catalog(GatewayConfig $config, string $id, string $user): bool
    {
        $caller = $config->principal($user);
        $catalog = new Catalog($caller, $config, $this->discovery, $this->resolver);
        $service = $catalog->service($id);
        if (!$service->discovery) {
            // Catalog exposes a static service only when at least one operation is visible.
            return true;
        }

        $deadline = new Deadline(error: 'discovery_timeout', seconds: $config->discoveryTimeout);
        if (null === $service->openApi?->contents) {
            $service = $catalog->target($service, $deadline);
        }
        $tools = $this->discovery->operations($service, $caller, refresh: true, dryRun: true, deadline: $deadline);

        return array_any($tools, static fn (Operation $tool) =>
            $service->policy->decide($caller, $config->default, $tool->policy)->visible());
    }

    /** Protected and POST-only endpoints may reject HEAD. Stop at the first response headers. */
    private function reachable(string $url): bool
    {
        $response = $this->http->request('HEAD', $url, [
            'max_redirects' => 0, 'max_duration' => 5, 'timeout' => 3, 'buffer' => false,
        ]);
        try {
            $status = $response->getStatusCode();

            return ($status >= 200 && $status < 400) || in_array($status, [400, 401, 403, 405, 406, 415], true);
        } finally {
            $response->cancel();
        }
    }
}
