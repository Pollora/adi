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
    case ToolCalled = 'tool_called';
    case ApprovalRequested = 'approval_requested';
}
