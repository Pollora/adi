<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

/**
 * The most sensitive data a task may send to a model provider.
 */
enum DataSensitivity: string
{
    /** Already published, or about to be. */
    case Public = 'public';

    /** Drafts, settings, unpublished figures. */
    case Internal = 'internal';

    /** Anything that identifies a person. */
    case Personal = 'personal';
}
