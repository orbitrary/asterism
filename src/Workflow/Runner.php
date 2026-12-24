<?php

declare(strict_types=1);

namespace App\Workflow;

use App\Gateway\Deadline;
use App\Gateway\ToolFailure;

/**
 * One runner per outer call. Nested workflows share its limits but have separate result scopes.
 *
 * @phpstan-type WorkflowResult array{result: mixed, completed: list<string>, skipped: list<string>}
 */
final class Runner
{
    private int $depth = 0;
    private int $remainingSteps = 32;
    private int $remainingBytes = 2_097_152;

    public function __construct(public readonly Deadline $deadline = new Deadline())
    {
    }

    /**
     * @param \Closure(string, \stdClass): array{result: mixed, ...} $invoke The gateway's authorized call path.
     * @return WorkflowResult
     */
    public function run(Workflow $workflow, \stdClass $input, \Closure $invoke): array
    {
        if ($this->depth >= Workflow::MAX_DEPTH) {
            throw new ToolFailure('workflow_depth_exceeded');
        }
        ++$this->depth;
        try {
            return $this->sequence($workflow, $input, $invoke);
        } finally {
            --$this->depth;
        }
    }

    /**
     * Record a confirmed success before processing its result, even if a later limit fails.
     *
     * @param \Closure(string, \stdClass): array{result: mixed, ...} $invoke
     * @return WorkflowResult
     */
    private function sequence(Workflow $workflow, \stdClass $input, \Closure $invoke): array
    {
        $context = ['input' => $input];
        $completed = $skipped = [];
        $active = $last = null;
        $mapping = new Mapping();
        try {
            foreach ($workflow->steps as $step) {
                $active = $step->id;
                $this->chargeStep();
                if (isset($step->when) && !Mapping::matches($step->when, $context)) {
                    $skipped[] = $active;
                    $active = null;
                    continue;
                }

                $args = $mapping->resolve($step->arguments ?? new \stdClass(), $context);
                $data = $invoke($step->tool, $args);
                $completed[] = $last = $active;
                $active = null;
                $context[$last] = ['result' => $this->store($data['result'])];
            }
            $result = null === $workflow->output
                ? ($context[$last]['result'] ?? null)
                : $mapping->resolve($workflow->output, $context, output: true);
            $payload = ['result' => $result, 'completed' => $completed, 'skipped' => $skipped];
            Mapping::encode($payload);
            $this->deadline->remaining();

            return $payload;
        } catch (ToolFailure $error) {
            throw $this->failure($error, $active, $completed, $skipped);
        }
    }

    /** Count skipped steps too, so branching cannot bypass the total work bound. */
    private function chargeStep(): void
    {
        $this->deadline->remaining();
        if (--$this->remainingSteps < 0) {
            throw new ToolFailure('workflow_step_limit');
        }
    }

    /** Expose only serialized data, including for SDK content objects. */
    private function store(mixed $value): mixed
    {
        $json = Mapping::encode($value, $this->remainingBytes);
        $this->remainingBytes -= strlen($json);

        return json_decode($json, depth: 65, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Suppress upstream data and retry hints. A failed side effect may already have taken place.
     *
     * @param list<string> $completed
     * @param list<string> $skipped
     */
    private function failure(ToolFailure $error, ?string $active, array $completed, array $skipped): ToolFailure
    {
        $details = [
            'cause' => $error->getMessage(),
            'failed_step' => $active,
            'completed' => $completed,
            'skipped' => $skipped,
            'retryable' => false,
        ];
        if ('confirmation_required' === $error->getMessage()) {
            if (!$completed) {
                return $error;
            }
            $details['confirmation'] = $error->payload()['confirmation'];
        }
        if ($action = $error->credentialAction()) {
            $details['credential_action'] = $action;
        }
        if ('workflow_failed' === $error->getMessage()) {
            $details['nested'] = $error->payload();
        }

        return new ToolFailure('workflow_failed', 424, $details);
    }
}
