<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Events;

use InvalidArgumentException;

final class CanonicalJson
{
    public static function encode(mixed $value): string
    {
        return json_encode(self::normalize($value, 0), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function normalize(mixed $value, int $depth): mixed
    {
        if ($depth > 64) {
            throw new InvalidArgumentException('JSON nesting exceeds supported depth.');
        }
        if (! is_array($value)) {
            if ($value !== null && ! is_scalar($value)) {
                throw new InvalidArgumentException('Only JSON scalar and array values are supported.');
            }

            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::normalize($item, $depth + 1);
        }

        return $value;
    }
}
