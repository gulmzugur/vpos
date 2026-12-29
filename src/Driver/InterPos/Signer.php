<?php

declare(strict_types=1);

namespace Vpos\Driver\InterPos;

use Vpos\Support\Sign;

/** Handles InterPOS request and callback signatures. */
final class Signer
{
    /** Sign the 3D Secure request fields. */
    public static function hash3D(
        string $shopCode,
        string $order,
        string $amount,
        string $okUrl,
        string $failUrl,
        string $txnType,
        string $installmentCount,
        string $rnd,
        string $merchantPass,
    ): string {
        return Sign::sha1Base64(
            $shopCode
            . $order
            . $amount
            . $okUrl
            . $failUrl
            . $txnType
            . $installmentCount
            . $rnd
            . $merchantPass,
        );
    }

    /**
     * Check the signature on a provider callback.
     *
     * @param array<string, mixed> $callback
     */
    public static function verifyCallback(array $callback, string $merchantPass): bool
    {
        $parameters = self::find($callback, 'HASHPARAMS');
        $received = self::find($callback, 'HASH');

        if ($parameters === '' || $received === '') {
            return false;
        }

        $names = array_filter(explode(':', $parameters), static fn (string $p): bool => $p !== '');
        if ($names === []) {
            return false;
        }

        $concatenated = '';
        foreach ($names as $name) {
            $concatenated .= self::find($callback, $name);
        }

        $expected = Sign::sha1Base64($concatenated . $merchantPass);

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
