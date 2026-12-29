<?php

declare(strict_types=1);

namespace Vpos\Driver\Nestpay;

use Vpos\Support\Sign;

/** Handles Nestpay request and callback signatures. */
final class Signer
{
    private const array EXCLUDED = ['hash', 'encoding', 'nationalidno', 'countdown'];

    /**
     * Sign the ordered fields using the version 3 format.
     *
     * @param array<string, scalar|null> $params
     */
    public static function hashV3(array $params, string $storeKey): string
    {
        $filtered = [];
        foreach ($params as $key => $value) {
            if (in_array(strtolower($key), self::EXCLUDED, true)) {
                continue;
            }
            $filtered[$key] = $value === null ? '' : (string) $value;
        }

        ksort($filtered, SORT_NATURAL | SORT_FLAG_CASE);

        $values = array_values($filtered);
        $values[] = $storeKey;

        $escaped = array_map(
            static fn (string $v): string => str_replace('|', '\\|', str_replace('\\', '\\\\', $v)),
            $values,
        );

        return Sign::sha512Base64(implode('|', $escaped));
    }

    /**
     * Check the signature on a provider callback.
     *
     * @param array<string, mixed> $callback
     */
    public static function verifyCallback(array $callback, string $storeKey): bool
    {
        $received = null;
        foreach ($callback as $key => $value) {
            if (strtolower($key) === 'hash' && is_string($value)) {
                $received = $value;
                break;
            }
        }

        if ($received === null || $received === '') {
            return false;
        }

        $parameters = [];
        foreach ($callback as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $parameters[$key] = $value;
            }
        }

        $expected = self::hashV3($parameters, $storeKey);

        return Sign::equals($expected, $received);
    }
}
