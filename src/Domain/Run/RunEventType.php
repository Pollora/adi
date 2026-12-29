<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Run;

/**
 * What happened during a run.
 */
enum RunEventType: string
{
    case StatusChanged = 'status_changed';
    case ModelCalled = 'model_called';
    /** Written before the tool runs: without the ToolCalled that follows, its outcome is unknown. */
    case ToolStarted = 'tool_started';
    case ToolCalled = 'tool_called';
    case ApprovalRequested = 'approval_requested';
    case ApprovalDecided = 'approval_decided';
}
