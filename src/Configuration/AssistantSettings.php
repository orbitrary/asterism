<?php

declare(strict_types=1);

namespace App\Configuration;

/** Request-local, operator-approved model endpoint and disclosure settings. */
final readonly class AssistantSettings
{
    public int $maxPromptBytes;

    /**
     * @param int|null $maxCandidates A null limit sends all disclosable contracts without ranking.
     * @param array<string|int, string> $groupMap PHP stores decimal group names as integer keys.
     * @param array<string, string> $deniedSummaries Exact qualified tool names mapped to public summaries.
     */
    public function __construct(
        public string $endpoint,
        public string $model,
        #[\SensitiveParameter] public ?string $apiKey = null,
        public array $groupMap = [],
        public array $deniedSummaries = [],
        public string $context = '',
        ?int $maxPromptBytes = null,
        public ?int $maxCandidates = null,
        public bool $inlineTool = false,
        public ?string $reasoningEffort = null,
    ) {
        $this->maxPromptBytes = $maxPromptBytes ?? (null === $maxCandidates ? 1_048_576 : 65_536);
    }

    /** @param array<string,string> $values Resolve credentials outside the YAML cache. */
    public static function fromConfig(
        ?\stdClass $node,
        YamlFiles $files,
        #[\SensitiveParameter] array $values = [],
    ): ?self {
        if (true !== ($node->enabled ?? false)) {
            return null;
        }
        $url = $node->endpoint;
        if (
            !filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, 'https://')
            || strpbrk($url, "\\@?#") || 0 === parse_url($url, PHP_URL_PORT)
        ) {
            throw new InvalidConfiguration('Invalid assistant endpoint. Use a fixed HTTPS URL.');
        }
        $key = isset($node->api_key) ? Environment::secret($node->api_key, $values) : null;
        if (null !== $key && !preg_match('#\A[A-Za-z0-9._~+/-]+=*\z#', $key)) {
            throw new InvalidConfiguration('Invalid assistant API key.');
        }

        $limit = $node->max_candidates ?? 'all';

        return new self(
            $url,
            $node->model,
            $key,
            (array) ($node->group_map ?? []),
            (array) ($node->denied_summaries ?? []),
            isset($node->context_file) ? $files->context($node->context_file) : '',
            isset($node->max_prompt_bytes) ? (int) $node->max_prompt_bytes : null,
            'all' === $limit ? null : (int) $limit,
            $node->inline_tool ?? false,
            $node->reasoning_effort ?? null,
        );
    }
}
