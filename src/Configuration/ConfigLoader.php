<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\OpenApiSource;
use App\Credentials\CredentialPlan;
use App\Gateway\ToolFailure;
use App\Storage\Vault;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Resolves secrets after file validation and rejects ambiguous identities and routes. */
final readonly class ConfigLoader
{
    public function __construct(
        private YamlFiles $files,
        #[Autowire('%env(ASTERISM_CONFIG)%')] private string $file,
        private ?Vault $vault = null,
        #[Autowire(env: 'default::DEFAULT_URI')] private ?string $defaultUri = null,
        #[Autowire('%kernel.environment%')] private string $environment = 'prod',
        #[Autowire(env: 'default::SYMFONY_PROJECT_DEFAULT_ROUTE_URL')] private ?string $projectRoute = null,
        #[Autowire(env: 'default::ASTERISM_UPDATE_URL')] private ?string $updateUrl = null,
    ) {
    }

    /** @throws InvalidConfiguration if any identifier or environment reference is invalid */
    public function load(): GatewayConfig
    {
        $root = $this->files->read($this->file);
        $security = SecuritySettings::fromConfig($root->settings ?? null, $this->vault, $this->deploymentUri());
        $connections = ConnectionCompiler::compile($root, fn (\stdClass $node) => $this->resolve($node, $security));

        return new GatewayConfig(
            $this->accounts($root->users),
            $connections,
            Decision::from($root->settings->policy ?? 'deny'),
            $root->help,
            $security,
            AssistantSettings::fromConfig($root->settings->assistant ?? null, $this->files),
            UpdateSettings::fromConfig($root->settings->updates ?? null, $this->updateUrl),
            (int) ($root->settings->discovery_timeout ?? GatewayConfig::DEFAULT_DISCOVERY_TIMEOUT),
            isset($root->settings->config->permit)
                ? new ConfigTool(Policy::fromConfig($root->settings->config), $root)
                : null,
            ConfirmationSettings::fromConfig($root, $security->origin, $this->vault),
        );
    }

    /** Ignore Symfony CLI's automatic HTTP routing address only when its project URL matches exactly. */
    private function deploymentUri(): ?string
    {
        if (
            'dev' === $this->environment
            && null !== $this->defaultUri
            && $this->projectRoute === $this->defaultUri . '/'
            && preg_match('~\Ahttp://127\.0\.0\.1:([1-9][0-9]{0,4})\z~', $this->defaultUri, $match)
            && (int) $match[1] <= 65535
        ) {
            return null;
        }

        return $this->defaultUri;
    }

    /**
     * @param list<\stdClass> $nodes
     * @return array<string, Principal>
     */
    private function accounts(array $nodes): array
    {
        $accounts = $ids = [];
        foreach ($nodes as $node) {
            $hash = Environment::secret($node->token_hash);
            if (!preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
                throw new InvalidConfiguration("Invalid token_hash for user $node->id.");
            }
            if (isset($accounts[$hash]) || isset($ids[$node->id])) {
                throw new InvalidConfiguration("Duplicate user ID or key at $node->id.");
            }
            $ids[$node->id] = true;
            $accounts[$hash] = new Principal($node->id, $node->username, $node->groups ?? []);
        }

        return $accounts;
    }

    /** @return array{?CredentialPlan, ?string, ?OpenApiSource} Resolve only operator-installed declarations. */
    private function resolve(\stdClass $node, SecuritySettings $security): array
    {
        $auth = isset($node->auth)
            ? CredentialPlan::fromConfig($node, $security, $this->vault?->configured() ?? false)
            : null;
        $token = isset($node->auth->credentials) ? Environment::secret($node->auth->credentials) : null;
        if (null !== $token) {
            try {
                $auth->headers($token);
            } catch (ToolFailure) {
                throw new InvalidConfiguration("Invalid credentials for $node->id.");
            }
        }

        $spec = 'openapi' === $node->type ? $this->files->specification($node->specs ?? '/openapi.json') : null;

        return [$auth, $token, $spec];
    }
}
