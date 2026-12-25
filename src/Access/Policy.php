<?php

declare(strict_types=1);

namespace App\Access;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Evaluate service and tool rules, capping aliases at the target decision. */
#[Exclude]
final readonly class Policy
{
    /**
     * @param list<string> $permit
     * @param list<string> $deny
     */
    public function __construct(
        public ?Decision $fallback = null,
        public array $permit = [],
        public array $deny = [],
        public bool $held = false,
        private ?self $target = null,
        public bool $confirm = false,
        public ?Decision $access = null,
    ) {
    }

    /** Translate a validated configuration node to one level of rules. */
    public static function fromConfig(\stdClass $node): self
    {
        return new self(
            Decision::tryFrom($node->policy ?? 'inherit'),
            $node->permit ?? [],
            $node->deny ?? [],
            'hold' === ($node->state ?? null),
            confirm: 'confirm' === ($node->state ?? null),
            access: isset($node->access) ? Decision::from($node->access) : null,
        );
    }

    /** Keep the original target restriction separate from the alias rule for selector export. */
    public function withTarget(self $target): self
    {
        return new self(
            $this->fallback,
            $this->permit,
            $this->deny,
            $this->held,
            $target,
            $this->confirm,
            $this->access
        );
    }

    /** Apply an exact administrative level without removing group checks or an alias target. */
    public function withAccess(Decision $access): self
    {
        return new self(null, $this->permit, $this->deny, false, $this->target, false, $access);
    }

    /** Preserve the forced state independently of the fallback policy when exporting a selector. */
    public function state(): ?string
    {
        return match (true) {
            $this->held => Decision::Hold->value,
            $this->confirm => Decision::Confirm->value,
            default => null,
        };
    }

    /** A hidden ancestor vetoes disclosure. Explicit group checks precede fallbacks. */
    public function decide(Principal $caller, Decision $default, ?self $tool = null): Decision
    {
        $tool ??= new self();
        if (in_array(Decision::Hidden, [$this->fallback, $tool->fallback, $this->access, $tool->access], true)) {
            return Decision::Hidden;
        }

        if (Decision::Deny === $this->access || Decision::Deny === $tool->access) {
            return Decision::Deny;
        }
        $target = $tool->target ? $this->decide($caller, $default, $tool->target) : null;
        if ($target && !$target->visible()) {
            return $target;
        }

        $result = $tool->access ?? $tool->fallback ?? $target ?? $this->access ?? $this->fallback ?? $default;
        foreach ([$this, $tool] as $level) {
            if (array_intersect($level->deny, $caller->groups)) {
                return Decision::Deny;
            }
            if ($level->permit) {
                if (!array_intersect($level->permit, $caller->groups)) {
                    return Decision::Deny;
                }
                $result = Decision::Permit;
            }
        }

        return match (true) {
            !$result->callable() => $result,
            Decision::Hold === $this->access || Decision::Hold === $tool->access => Decision::Hold,
            $this->held || $tool->held || Decision::Hold === $target => Decision::Hold,
            Decision::Confirm === $this->access || Decision::Confirm === $tool->access => Decision::Confirm,
            $this->confirm || $tool->confirm || Decision::Confirm === $target => Decision::Confirm,
            default => $result,
        };
    }
}
