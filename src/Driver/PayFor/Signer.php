<?php

declare(strict_types=1);

namespace Vpos\Driver\PayFor;

use Vpos\Support\Sign;

/** Handles PayFor request and callback signatures. */
final class Signer
{
    /** Sign the 3D Secure request fields. */
    public static function hash3D(
        string $mbrId,
        string $order,
        string $amount,
        string $okUrl,
        string $failUrl,
        string $txnType,
        string $installmentCount,
        string $rnd,
        string $merchantPass,
    ): string {
        $plain = $mbrId
            . $order
            . $amount
            . $okUrl
            . $failUrl
            . $txnType
            . $installmentCount
            . $rnd
            . $merchantPass;

        return Sign::sha1Base64($plain);
    }

    /**
     * Check the signature on a provider callback.
     *
     * @param array<string, mixed> $callback
     */
    public static function verifyCallback(
        array $callback,
        string $merchantId,
        string $merchantPass,
        string $userCode,
    ): bool {
        $received = self::text($callback, 'ResponseHash');
        if ($received === '') {
            return false;
        }

        $plain = $merchantId
            . $merchantPass
            . self::text($callback, 'OrderId')
            . self::text($callback, 'AuthCode')
            . self::text($callback, 'ProcReturnCode')
            . self::text($callback, '3DStatus')
            . self::text($callback, 'ResponseRnd')
            . $userCode;

        $expected = Sign::sha1Base64($plain);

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
