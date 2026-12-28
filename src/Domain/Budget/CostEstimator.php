<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Budget;

use JsonException;
use Pollora\Adi\Domain\Exception\UnpricedModelException;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Model\TokenUsage;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\PricingSource;

/**
 * What a call to a model is likely to cost at most, to set aside before making it.
 *
 * The prompt is counted as one token for two bytes, a cautious figure for prose
 * and code but no guarantee for every text, and the answer as long as the
 * request allows. The real cost, debited afterwards even above the estimate, is
 * what the provider reports.
 */
final class CostEstimator
{
    private const int BYTES_PER_TOKEN = 2;

    /** Tokens a provider adds around each message and tool to mark them. */
    private const int TOKENS_PER_ENTRY = 10;

    public function __construct(private readonly PricingSource $prices) {}

    /**
     * @throws UnpricedModelException
     * @throws JsonException When the request cannot be measured: it is not sent.
     */
    public function estimate(ModelRequest $request): Money
    {
        $price = $this->prices->priceOf($request->model) ?? throw UnpricedModelException::for($request->model);

        return $price->costOf(new TokenUsage($this->inputTokens($request), $request->maxOutputTokens));
    }

    /**
     * The tokens a request sends, counted on the generous side.
     */
    public function inputTokens(ModelRequest $request): int
    {
        $prompt = [$request->instructions, $request->messages, $request->tools, $request->outputSchema];
        // Accented and non-Latin text stays as sent: escaped, it would count three times over.
        $bytes = strlen(json_encode($prompt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));

        return intdiv($bytes, self::BYTES_PER_TOKEN) + self::TOKENS_PER_ENTRY * (1 + count($request->messages) + count($request->tools));
    }
}
