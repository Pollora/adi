<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;

/**
 * What the task needs from a model. The site chooses the model.
 *
 * A value left out takes the default of TaskProfile.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Profile implements AgentAttribute
{
    /**
     * @param  ModelTier|null  $tier  How capable a model the task needs.
     * @param  DataSensitivity|null  $sensitivity  The most sensitive data it may send.
     * @param  bool|null  $vision  Whether it reads images.
     * @param  int|null  $minContextTokens  How much it must be able to read at once.
     * @param  bool|null  $interactive  Whether a person waits for the answer.
     */
    public function __construct(
        private ?ModelTier $tier = null,
        private ?DataSensitivity $sensitivity = null,
        private ?bool $vision = null,
        private ?int $minContextTokens = null,
        private ?bool $interactive = null,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function applyTo(AgentBuilder $agent): void
    {
        $agent->profile($this->tier, $this->sensitivity, $this->vision, $this->minContextTokens, $this->interactive);
    }
}
