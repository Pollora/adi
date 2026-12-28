<?php

declare(strict_types=1);

/*
 * Stands for the prompt builder of core: it records what it is told and answers
 * with a result given in advance.
 */

final class RecordingPrompt
{
    /** @var array<int, mixed> */
    public array $messages = [];

    /** @var array<string, array<int, mixed>> */
    public array $calls = [];

    public function __construct(public object $result) {}

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): object
    {
        if ($method === 'generate_text_result') {
            return $this->result;
        }

        $this->calls[$method] = $arguments;

        return $this;
    }
}
