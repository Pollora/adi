<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Model;

/**
 * Who a message of the conversation comes from.
 */
enum MessageRole: string
{
    case User = 'user';
    case Model = 'model';
    case Tool = 'tool';
}
