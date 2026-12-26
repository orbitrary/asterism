<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Account\Accounts;
use App\Catalog\OpenApiSource;
use App\Credentials\CredentialPlan;
use App\Credentials\ServiceSecrets;
use App\Gateway\ToolFailure;
use App\Storage\StorageFailure;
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
        private ?Settings $settings = null,
        private ?DefinitionStore $definitions = null,
        private ?Accounts $users = null,
        private ?ServiceSecrets $secrets = null,
    ) {
    }

    /**
     * @throws InvalidConfiguration If any identifier or environment reference is invalid.
     * @throws StorageFailure If managed definitions, settings or credentials cannot be read.
     */
    public function load(): GatewayConfig
    {
        return $this->compile($this->definitions?->read());
    }

    /** Unresolved editable declarations. Never include API users, identity settings or resolved credentials. */
    public function definitions(bool $fromProfile = false): \stdClass
    {
        if (!$fromProfile && null !== $active = $this->definitions?->read()) {
            return $active;
        }
        $root = $this->files->read($this->file);

        return (object) [
            'connections' => $root->connections, 'tools' => $root->tools, 'specifications' => new \stdClass(),
        ];
    }

    /** Compile a proposed complete replacement without making it visible to other requests. */
    public function compile(?\stdClass $definitions): GatewayConfig
    {
        $root = $this->files->read($this->file);
        if ($definitions) {
            $root->connections = $definitions->connections;
            $root->tools = $definitions->tools;
        }
        $values = $this->settings?->configured();
        if (null !== $values) {
            $root->settings = RuntimeSettings::apply($root->settings ?? new \stdClass(), $values);
        }
        $security = SecuritySettings::fromConfig(
            $root->settings ?? null,
            $this->vault,
            $values['DEFAULT_URI'] ?? $this->deploymentUri(),
            $values,
        );
        $connections = ConnectionCompiler::compile($root, fn (\stdClass $node) => $this->resolve(
            $node,
            $security,
            $definitions->specifications->{$node->id} ?? null,
        ));

        return new GatewayConfig(
            $this->accounts($root->users),
            $connections,
            Decision::from($root->settings->policy ?? 'deny'),
            $root->help,
            $security,
            AssistantSettings::fromConfig($root->settings->assistant ?? null, $this->files, $values ?? []),
            UpdateSettings::fromConfig($root->settings->updates ?? null, $this->updateUrl),
            (int) ($root->settings->discovery_timeout ?? GatewayConfig::DEFAULT_DISCOVERY_TIMEOUT),
            isset($root->settings->config->permit)
                ? new ConfigTool(Policy::fromConfig($root->settings->config), $root)
                : null,
            ConfirmationSettings::fromConfig($root, $security->origin, $this->vault),
            $this->users,
            self::knownGroups($root),
        );
    }

    /** @return list<string> Only local declarations count. Never inspect remote schemas or tool arguments. */
    private static function knownGroups(\stdClass $root): array
    {
        $names = [];
        foreach ($root->users as $user) {
            foreach ($user->groups ?? [] as $group) {
                $names[$group] = $group;
            }
        }
        foreach ([$root, ...$root->connections] as $node) {
            $policy = $node === $root ? ($node->settings->config ?? null) : $node;
            $overrides = array_values((array) ($node->discovery->groups ?? []));
            foreach ([$policy, ...($node->tools ?? []), ...$overrides] as $rule) {
                foreach (['permit', 'deny'] as $key) {
                    foreach ($rule->$key ?? [] as $group) {
                        $names[$group] = $group;
                    }
                }
            }
        }

        return array_values($names);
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
    private function resolve(\stdClass $node, SecuritySettings $security, ?string $upload): array
    {
        $auth = isset($node->auth)
            ? CredentialPlan::fromConfig($node, $security, $this->vault?->configured() ?? false)
            : null;
        $token = isset($node->auth->credentials)
            ? ($this->secrets?->resolve($node) ?? Environment::secret($node->auth->credentials)) : null;
        if (null !== $token) {
            try {
                $auth->headers($token);
            } catch (ToolFailure) {
                throw new InvalidConfiguration("Invalid credentials for $node->id.");
            }
        }

        $spec = null;
        if ('openapi' === $node->type) {
            $spec = null !== $upload
                ? new OpenApiSource('upload', $upload)
                : $this->files->specification($node->specs ?? '/openapi.json');
        }

        return [$auth, $token, $spec];
    }
}
