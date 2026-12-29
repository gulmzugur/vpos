<?php

declare(strict_types=1);

namespace Vpos\Driver\Garanti;

use Vpos\Support\Sign;

/** Handles Garanti BBVA GVPS request and callback signatures. */
final class Signer
{
    /** Derive the terminal authentication value. */
    public static function securityData(string $password, string $terminalId): string
    {
        $terminal = str_pad($terminalId, 9, '0', STR_PAD_LEFT);

        return strtoupper(Sign::sha1Hex($password . $terminal));
    }

    /** Sign the 3D Secure request fields. */
    public static function hash3D(
        string $terminalId,
        string $order,
        string $amount,
        string $currencyCode,
        string $successUrl,
        string $errorUrl,
        string $txType,
        string $installmentCount,
        string $storeKey,
        string $password,
    ): string {
        $security = self::securityData($password, $terminalId);
        $plain = $terminalId
            . $order
            . $amount
            . $currencyCode
            . $successUrl
            . $errorUrl
            . $txType
            . $installmentCount
            . $storeKey
            . $security;

        return strtoupper(Sign::sha512Hex($plain));
    }

    /** Sign an API transaction. */
    public static function hashApi(
        string $order,
        string $terminalId,
        string $cardNumber,
        string $amount,
        string $currencyCode,
        string $password,
    ): string {
        $security = self::securityData($password, $terminalId);
        $plain = $order . $terminalId . $cardNumber . $amount . $currencyCode . $security;

        return strtoupper(Sign::sha512Hex($plain));
    }

    /**
     * Check the signature on a provider callback.
     *
     * @param array<string, mixed> $callback
     */
    public static function verifyCallback(array $callback, string $storeKey): bool
    {
        $parameters = self::find($callback, 'hashparams');
        $received = self::find($callback, 'hash');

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

        $expected = strtoupper(Sign::sha512Hex($concatenated . $storeKey));

        return Sign::equals($expected, strtoupper($received));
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
