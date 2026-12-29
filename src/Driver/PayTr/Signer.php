<?php

declare(strict_types=1);

namespace Vpos\Driver\PayTr;

use Vpos\Support\Sign;

/** Handles PayTR request and callback signatures. */
final class Signer
{
    /** Generate the PayTR authentication token. */
    public static function token(string $concatenated, string $merchantSalt, string $merchantKey): string
    {
        return Sign::hmacSha256Base64($concatenated . $merchantSalt, $merchantKey);
    }

    /**
     * Check the signature on a provider callback.
     *
     * @param array<string, mixed> $callback
     */
    public static function verifyCallback(array $callback, string $merchantSalt, string $merchantKey): bool
    {
        $received = self::text($callback, 'hash');
        if ($received === '') {
            return false;
        }

        $plain = self::text($callback, 'merchant_oid')
            . $merchantSalt
            . self::text($callback, 'status')
            . self::text($callback, 'total_amount');

        $expected = Sign::hmacSha256Base64($plain, $merchantKey);

        return Sign::equals($expected, $received);
    }

    /**
     * Read a scalar response field as text.
     *
     * @param array<string, mixed> $data
     */
    private static function text(array $data, string $key): string
    {
        return isset($data[$key]) && is_scalar($data[$key]) ? (string) $data[$key] : '';
    }
}
