<?php

declare(strict_types=1);

namespace Vpos\Driver\Param;

use Vpos\Support\Sign;

/** Handles Param request and callback signatures. */
final class Signer
{
    /**
     * Compute the signature for an outgoing request.
     *
     * @param list<string> $parts
     */
    public static function requestHash(array $parts): string
    {
        $plain = implode('', $parts);
        $encoded = mb_convert_encoding($plain, 'ISO-8859-9', 'UTF-8');

        return Sign::sha1Base64($encoded);
    }

    /**
     * Validate the 3D Secure callback signature.
     *
     * @param array<string, mixed> $callback
     */
    public static function verify3DCallback(array $callback, string $guid): bool
    {
        $received = self::text($callback, 'islemHash');
        if ($received === '') {
            return false;
        }

        $plain = self::text($callback, 'islemGUID')
            . self::text($callback, 'md')
            . self::text($callback, 'mdStatus')
            . self::text($callback, 'orderId')
            . $guid;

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
