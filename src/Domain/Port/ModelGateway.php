<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Exception\ModelCallException;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Model\ModelResponse;

/**
 * Talks to a model provider.
 */
interface ModelGateway
{
    /**
     * Make one attempt, on exactly the model the request names.
     *
     * An implementation never substitutes another model, even when the client
     * underneath offers to: the model was chosen for the sensitivity of the data.
     * It returns tool calls without running them. Retries and fallbacks belong to
     * the caller.
     *
     * @throws ModelCallException
     */
    public function send(ModelRequest $request): ModelResponse;
}
