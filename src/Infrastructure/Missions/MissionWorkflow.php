<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Missions;

use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Exceptions\StaleWorkflowRunException;
use NeuronAI\Exceptions\WorkflowRefusedException;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\Workflow;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use NeuronAI\Workflow\WorkflowStatus;
use Pollora\Adi\Application\AdvanceMission;
use Pollora\Adi\Domain\Port\MissionStore;

/**
 * Runs a mission as a Neuron workflow that holds no process while it waits. The
 * workflow says who is moving the mission and survives a crash; where the mission
 * stands is in the MissionStore.
 */
final readonly class MissionWorkflow
{
    private const int PASSES = 50;

    /**
     * @param  int  $leaseSeconds  A process silent for longer is taken for dead. A pass is short.
     */
    public function __construct(private AdvanceMission $mission, private MissionStore $store, private WpdbWorkflowPersistence $persistence, private int $leaseSeconds = 300) {}

    /**
     * Carry a mission as far as it can go now. Called as often as wanted, by any process.
     */
    public function drive(string $missionRunId): void
    {
        $partition = 'adi-mission:'.$missionRunId;
        $workflow = Workflow::make($partition)
            ->setPersistence($this->persistence)
            ->setStartEvent(new AdvanceEvent)
            ->setLeaseTimeout($this->leaseSeconds)
            ->addNodes([new AdvanceNode(fn (): bool => $this->mission->advance($missionRunId)), new PauseNode]);

        // A run that ends while the mission is moved is seen before letting go.
        for ($pass = 0; $pass < self::PASSES && $this->mission->actionable($missionRunId); $pass++) {
            try {
                if ($this->store->find($missionRunId)?->status->isOver() === true) {
                    $this->close($missionRunId, $partition);

                    return;
                }

                $held = $workflow->inspect();

                if (! $held instanceof WorkflowRunSnapshot) {
                    $workflow->run();
                } elseif ($held->status === WorkflowStatus::Suspended) {
                    $workflow->run(ExecutionRequest::resume([], $held->runId, $held->executionAttempt));
                } elseif ($held->status === WorkflowStatus::Failed || ($held->leaseExpiresAt ?? 0) <= time()) {
                    $workflow->run(ExecutionRequest::resume(expectedRunId: $held->runId, expectedExecutionAttempt: $held->executionAttempt));
                } else {
                    // Another process is at it: it looks again before letting go.
                    return;
                }
            } catch (UnreadableWorkflowException) {
                // The mission table holds where the mission stands: the engine starts over from it.
                $this->persistence->forget($partition);
            } catch (RunInFlightException|StaleWorkflowRunException|WorkflowRefusedException) {
                // Another process came first.
                return;
            }
        }
    }

    /**
     * A mission that ended is closed once its runs are; until then the sweep comes back.
     */
    private function close(string $missionRunId, string $partition): void
    {
        if ($this->mission->cleared($missionRunId)) {
            $this->persistence->forget($partition);
            $this->store->close($missionRunId);
        }
    }
}
