<?php

declare(strict_types=1);

namespace Pollora\Adi\Tests\Fixtures\Testing;

use Pollora\Adi\Attributes\Agent;
use Pollora\Adi\Attributes\Budget;
use Pollora\Adi\Attributes\Output;
use Pollora\Adi\Attributes\Uses;
use Pollora\Adi\BaseAgent;
use Pollora\Adi\Tests\Fixtures\Agents\SeoTitle;

/**
 * The agent of the testing example in the README.
 */
#[Agent('title-writer')]
#[Uses('site/read-post', 'site/delete-draft')]
#[Budget(perRun: 0.10)]
#[Output(SeoTitle::class)]
final class TitleWriter extends BaseAgent
{
    public function instructions(): string
    {
        return 'Write a better title, then delete the draft it replaces.';
    }
}
