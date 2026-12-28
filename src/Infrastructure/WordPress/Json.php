<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use JsonException;
use Pollora\Adi\Domain\Exception\RunStoreException;

/**
 * How structured values are stored: plain JSON, never PHP serialisation, which
 * would let a row create objects when it is read.
 *
 * Text outside ASCII is escaped, so that a table without utf8mb4 keeps it too.
 *
 * @internal
 */
final class Json
{
    /**
     * @param  array<array-key, mixed>  $value
     *
     * @throws RunStoreException
     */
    public static function encode(array $value): string
    {
        try {
            // A tool may return bytes that are not UTF-8: they are replaced, the run goes on.
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (JsonException $exception) {
            throw RunStoreException::writeFailed($exception->getMessage());
        }
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws RunStoreException
     */
    public static function decode(string $json): array
    {
        try {
            $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw RunStoreException::readFailed($exception->getMessage());
        }

        if (! is_array($value)) {
            throw RunStoreException::readFailed('A stored value is not a list or an object.');
        }

        return $value;
    }
}
