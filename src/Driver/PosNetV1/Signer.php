<?php

declare(strict_types=1);

namespace Vpos\Driver\PosNetV1;

use Vpos\Support\Sign;

/** Handles PosNet V1 request and callback signatures. */
final class Signer
{
    /**
     * Compute the provider's request hash.
     *
     * @param list<string> $values
     */
    public static function hash(array $values, string $secretKey): string
    {
        return Sign::sha256Base64(implode('', $values) . $secretKey);
    }

    /**
     * Check the signature on a provider callback.
     *
     * @param array<string, mixed> $callback
     */
    public static function verifyCallback(array $callback, string $secretKey): bool
    {
        $parameters = self::find($callback, 'MacParams');
        $received = self::find($callback, 'Mac');

        if ($parameters === '' || $received === '') {
            return false;
        }

        $names = array_filter(explode(':', $parameters), static fn (string $p): bool => $p !== '');
        if ($names === []) {
            return false;
        }

        $values = [];
        foreach ($names as $name) {
            $values[] = self::find($callback, $name);
        }

        $expected = self::hash($values, $secretKey);

        return Sign::equals($expected, $received);
    }

    /**
     * Find a signed field using a case-insensitive key.
     *
     * @param array<string, mixed> $data
     */
    private static function find(array $data, string $key): string
    {
        if (isset($data[$key]) && is_scalar($data[$key])) {
            return (string) $data[$key];
        }

        $lower = strtolower($key);
        foreach ($data as $k => $v) {
            if (strtolower($k) === $lower && is_scalar($v)) {
                return (string) $v;
            }
        }

        return '';
    }
}
