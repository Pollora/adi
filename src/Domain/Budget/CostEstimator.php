<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Budget;

use Pollora\Adi\Domain\Exception\UnpricedModelException;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Model\TokenUsage;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\PricingSource;

/**
 * What a call to a model may cost at most, to set aside before making it.
 *
 * The prompt is counted as one token for two bytes, which is more than the
 * tokenizers in use produce for prose, code or non-Latin text, and the answer
 * as long as the request allows. The real cost, debited afterwards, is what
 * the provider reports.
 */
final class CostEstimator
{
    private const int BYTES_PER_TOKEN = 2;

    /** Tokens a provider adds around each message and tool to mark them. */
    private const int TOKENS_PER_ENTRY = 10;

    public function __construct(private readonly PricingSource $prices) {}

    /**
     * @throws UnpricedModelException
     */
    public function estimate(ModelRequest $request): Money
    {
        $price = $this->prices->priceOf($request->model) ?? throw UnpricedModelException::for($request->model);
        $prompt = [$request->instructions, $request->messages, $request->tools, $request->outputSchema];
        // Accented and non-Latin text stays as sent: escaped, it would count three times over.
        $bytes = strlen((string) json_encode($prompt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        $input = intdiv($bytes, self::BYTES_PER_TOKEN) + self::TOKENS_PER_ENTRY * (1 + count($request->messages) + count($request->tools));

        return $price->costOf(new TokenUsage($input, $request->maxOutputTokens));
    }
}
