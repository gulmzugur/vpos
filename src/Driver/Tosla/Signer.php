<?php

declare(strict_types=1);

namespace Vpos\Driver\Tosla;

use Vpos\Support\Sign;

/** Handles Tosla request and callback signatures. */
final class Signer
{
    /** Compute the signature for an outgoing request. */
    public static function requestHash(
        string $apiPass,
        string $clientId,
        string $apiUser,
        string $rnd,
        string $timeSpan,
    ): string {
        return Sign::sha512Base64($apiPass . $clientId . $apiUser . $rnd . $timeSpan);
    }

    /**
     * Validate the 3D Secure callback signature.
     *
     * @param array<string, mixed> $callback
     */
    public static function verify3DCallback(
        array $callback,
        string $apiPass,
        string $clientId,
        string $apiUser,
    ): bool {
        $received = self::text($callback, 'Hash');
        $parameters = self::text($callback, 'HashParameters');
        if ($received === '' || $parameters === '') {
            return false;
        }

        $data = $callback;
        $data['ClientId'] = $clientId;
        $data['ApiUser'] = $apiUser;

        $concat = $apiPass;
        foreach (explode(',', $parameters) as $param) {
            $key = trim($param);
            if ($key === '') {
                continue;
            }
            $concat .= self::text($data, $key);
        }

        $expected = Sign::sha512Base64($concat);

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
