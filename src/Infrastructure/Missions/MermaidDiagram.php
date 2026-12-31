<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Missions;

use NeuronAI\Workflow\Exporter\MermaidExporter;
use NeuronAI\Workflow\Exporter\WorkflowGraph;
use NeuronAI\Workflow\Exporter\WorkflowGraphEdge;
use NeuronAI\Workflow\Exporter\WorkflowGraphVertex;
use NeuronAI\Workflow\Exporter\WorkflowGraphVertexType;
use Pollora\Adi\Domain\Mission\MissionStep;
use Pollora\Adi\Domain\Mission\StepKind;
use Pollora\Adi\Domain\Mission\StepState;

/**
 * A mission as a Mermaid diagram, written by the exporter of Neuron.
 *
 * The node of the n-th step is `s<n>`, from 0: a page can colour it by its status.
 * Ids are numbers because a step named `end` would break the syntax.
 */
final class MermaidDiagram
{
    /**
     * @param  list<MissionStep|StepState>  $steps
     */
    public function of(array $steps): string
    {
        $graph = new WorkflowGraph('s0');
        $ids = [];

        foreach ($steps as $rank => $step) {
            $ids[$step->id] = 's'.$rank;
            // A label is shown, never read as a line of the diagram.
            $label = (string) preg_replace('/[\x00-\x1F<>]+/', ' ', $step->label);
            $graph->addVertex(new WorkflowGraphVertex($ids[$step->id], $label, $step->kind === StepKind::Checkpoint ? WorkflowGraphVertexType::ParallelSplit : WorkflowGraphVertexType::Event));

            foreach ($step->after as $before) {
                $graph->addEdge(new WorkflowGraphEdge($ids[$before], $ids[$step->id]));
            }
        }

        return (new MermaidExporter)->export($graph);
    }
}
