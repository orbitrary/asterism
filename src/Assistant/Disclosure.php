<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Access\Decision;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Configuration\AssistantSettings;
use App\Configuration\GatewayConfig;
use App\Credentials\CredentialPlan;
use App\Gateway\ToolFailure;

/** Keep model disclosure separate from the catalog used by list, help and execution. */
final class Disclosure
{
    public readonly AssistantSettings $settings;
    /** @var list<string> Only operator-approved aliases, never the caller's raw group list. */
    public readonly array $groups;
    /** @var array<string, string> Approved summaries for operations actually denied to this caller. */
    private array $denied = [];
    /** @var list<string> Known credentials to check for accidental echoes, never serialized into prompts. */
    private array $secrets;

    /** Use the request's current identity and configuration. No model-specific state survives this request. */
    public function __construct(#[\SensitiveParameter] GatewayConfig $config, #[\SensitiveParameter] Principal $caller)
    {
        $this->settings = $config->assistant;
        $groups = [];
        foreach ($caller->groups as $group) {
            if (isset($this->settings->groupMap[$group])) {
                $groups[] = $this->settings->groupMap[$group];
            }
        }
        sort($groups, SORT_STRING);
        $this->groups = array_values(array_unique($groups));
        $this->secrets = array_values(array_filter([
            $this->settings->apiKey, $caller->subjectToken, ...array_values($caller->claims),
            $config->security->provider['client_secret'] ?? null, $config->security->provider['bind_password'] ?? null,
            $config->security->exchange['client_secret'] ?? null,
        ], 'is_string'));
        foreach ($config->connections as $service) {
            $this->protect(...$service->secrets());
        }
    }

    /** Reject accidental echoes of request-local credentials, including the inbound bearer key. */
    public function protect(#[\SensitiveParameter] string ...$values): void
    {
        foreach ($values as $value) {
            if ('' !== $value) {
                $this->secrets[] = $value;
            }
        }
    }

    /** An approved summary cannot change a hidden decision or disclose an upstream description. */
    public function observe(string $name, Decision $access): void
    {
        if (Decision::Deny === $access && isset($this->settings->deniedSummaries[$name])) {
            $this->denied[$name] = $this->settings->deniedSummaries[$name];
        }
    }

    /** A fully restricted service must not trigger discovery, exchange or a personal credential lookup. */
    public function restricted(Connection $service, Principal $caller, Decision $default): void
    {
        foreach ($this->settings->deniedSummaries as $name => $summary) {
            [$prefix, $remote] = explode('_', $name, 2);
            if ($service->prefix === $prefix && ($policy = $service->discovery->declared($remote))) {
                $this->observe($name, $service->policy->decide($caller, $default, $policy));
            }
        }
    }

    /** @return array<string, string> Qualified names and summaries only, after visible discovery completes. */
    public function denied(): array
    {
        return $this->denied;
    }

    /** Check canonical JSON before wrapping it as chat content and after decoding model output. */
    public function check(#[\SensitiveParameter] string $json, bool $response = false): void
    {
        if (CredentialPlan::echoed($json, $this->secrets)) {
            throw $response
                ? new ToolFailure('invalid_assistant_response', 502)
                : new ToolFailure('unsafe_assistant_input');
        }
    }
}
