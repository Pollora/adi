<?php

declare(strict_types=1);

namespace Pollora\Adi;

/**
 * An agent written as a class: attributes for what is fixed, this class for the rest.
 *
 * The class describes the agent, it does not run it. An instance is created
 * each time the definition is read, so keep the constructor light.
 */
abstract class BaseAgent
{
    /**
     * What the agent is asked to do.
     */
    abstract public function instructions(): string;

    /**
     * Complete the attributes with what is only known at run time, such as an option.
     *
     * Called after the attributes, so what is said here wins.
     */
    public function configure(AgentBuilder $agent): void {}
}
