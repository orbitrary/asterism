<?php

declare(strict_types=1);

namespace App\Tests\Workflow;

use App\Gateway\Deadline;
use App\Gateway\ToolFailure;
use App\Workflow\Runner;
use App\Workflow\Workflow;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/** Check the shared work limits and the boundary between local step scopes. */
final class RunnerTest extends TestCase
{
    /** A slow successful write must be reported even when there is no time for the next step. */
    public function testDeadline(): void
    {
        $clock = new MockClock();
        $deadline = new Deadline($clock);
        $clock->sleep(29.5);
        self::assertSame(0.5, $deadline->remaining());
        $calls = 0;
        try {
            (new Runner($deadline))->run($this->sequence(2), new \stdClass(), static function () use ($clock, &$calls) {
                ++$calls;
                $clock->sleep(1);

                return ['result' => []];
            });
            self::fail('A workflow continued after expiry.');
        } catch (ToolFailure $error) {
            self::assertSame('workflow_timeout', $error->payload()['cause']);
            self::assertSame(['s1'], $error->payload()['completed']);
        }
        self::assertSame(1, $calls);
    }

    /** At most 32 steps across all nested scopes, including calls to child workflows. */
    public function testSharedStepLimit(): void
    {
        $runner = new Runner();
        $count = 0;
        $leaf = static function () use (&$count) {
            ++$count;

            return ['result' => 1];
        };
        try {
            $runner->run(
                $this->sequence(2),
                new \stdClass(),
                fn () => $runner->run($this->sequence(16), new \stdClass(), $leaf)
            );
            self::fail('Nested workflow reset the step count.');
        } catch (ToolFailure $error) {
            self::assertSame('workflow_step_limit', $error->payload()['nested']['cause']);
            self::assertSame(['s1'], $error->payload()['completed']);
            self::assertCount(14, $error->payload()['nested']['completed']);
            self::assertSame(30, $count);
        }
    }

    /** Defensive depth check is independent of the configuration compiler. */
    public function testRuntimeDepthLimit(): void
    {
        $runner = new Runner();
        $call = function () use ($runner, &$call) {
            return $runner->run($this->sequence(1), new \stdClass(), $call);
        };
        try {
            $call();
            self::fail('Unbounded recursion.');
        } catch (ToolFailure $error) {
            $cause = $error->payload();
            for ($i = 1; $i < Workflow::MAX_DEPTH; ++$i) {
                $cause = $cause['nested'];
            }
            self::assertSame('workflow_depth_exceeded', $cause['cause']);
        }
    }

    /** Retaining multiple successful results consumes one cumulative budget. */
    public function testIntermediateBytes(): void
    {
        $data = str_repeat('x', 710_000);
        try {
            (new Runner())->run($this->sequence(4), new \stdClass(), static fn () => ['result' => $data]);
            self::fail('Oversized intermediate data.');
        } catch (ToolFailure $error) {
            self::assertSame('workflow_payload_too_large', $error->payload()['cause']);
            self::assertSame(['s1', 's2', 's3'], $error->payload()['completed']);
            self::assertNull($error->payload()['failed_step']);
        }
    }

    /** A late output failure must never suggest that completed steps were rolled back. */
    public function testInvalidOutput(): void
    {
        $workflow = new Workflow($this->sequence(1)->steps, '{s1.result.missing}');
        try {
            (new Runner())->run($workflow, new \stdClass(), static fn () => ['result' => new \stdClass()]);
            self::fail('Missing output reference.');
        } catch (ToolFailure $error) {
            self::assertSame('missing_reference', $error->payload()['cause']);
            self::assertSame(['s1'], $error->payload()['completed']);
            self::assertNull($error->payload()['failed_step']);
            self::assertFalse($error->payload()['retryable']);
        }
    }

    /** Conditions can read earlier results. An omitted output selects the last completed step. */
    public function testConditionalDataFlow(): void
    {
        $steps = $this->sequence(3)->steps;
        $steps[1]->when = (object) ['value' => '{s1.result}', 'equals' => true];
        $steps[2]->when = (object) ['value' => '{s2.result}', 'equals' => 'yes'];
        $results = [true, false];
        $data = (new Runner())->run(new Workflow($steps), new \stdClass(), static function () use (&$results) {
            return ['result' => array_shift($results)];
        });
        self::assertSame(['result' => false, 'completed' => ['s1', 's2'], 'skipped' => ['s3']], $data);
    }

    /** Create distinct step labels in a single scope. */
    private function sequence(int $count): Workflow
    {
        return new Workflow(array_map(
            static fn ($n) => (object) ['id' => 's' . $n, 'tool' => 'up_test'],
            range(1, $count),
        ));
    }
}
