<?php

declare(strict_types=1);

namespace Vpos\Driver\Akbank;

use Vpos\Support\Sign;

/** Handles Akbank request and callback signatures. */
final class Signer
{
    /** Sign the serialized HTTP request body. */
    public static function hashBody(string $jsonBody, string $secretKey): string
    {
        return Sign::hmacSha512Base64($jsonBody, $secretKey);
    }

    /**
     * Sign the browser form for 3D Secure.
     *
     * @param array<string, string> $inputs
     */
    public static function hash3DForm(array $inputs, string $secretKey): string
    {
        $fields = [
            $inputs['paymentModel'] ?? '',
            $inputs['txnCode'] ?? '',
            $inputs['merchantSafeId'] ?? '',
            $inputs['terminalSafeId'] ?? '',
            $inputs['orderId'] ?? '',
            $inputs['lang'] ?? '',
            $inputs['amount'] ?? '',
            $inputs['ccbRewardAmount'] ?? '',
            $inputs['pcbRewardAmount'] ?? '',
            $inputs['xcbRewardAmount'] ?? '',
            $inputs['currencyCode'] ?? '',
            $inputs['installCount'] ?? '',
            $inputs['okUrl'] ?? '',
            $inputs['failUrl'] ?? '',
            $inputs['emailAddress'] ?? '',
            $inputs['subMerchantId'] ?? '',
            $inputs['creditCard'] ?? '',
            $inputs['expiredDate'] ?? '',
            $inputs['cvv'] ?? '',
            $inputs['randomNumber'] ?? '',
            $inputs['requestDateTime'] ?? '',
            $inputs['b2bIdentityNumber'] ?? '',
        ];

        return Sign::hmacSha512Base64(implode('', $fields), $secretKey);
    }

    /**
     * Check the signature on a provider callback.
     *
     * @param array<string, mixed> $callback
     */
    public static function verifyCallback(array $callback, string $secretKey): bool
    {
        $parameters = self::text($callback, 'hashParams');
        $received = self::text($callback, 'hash');

        if ($parameters === '' || $received === '') {
            return false;
        }

        $names = array_filter(explode('+', $parameters), static fn (string $p): bool => $p !== '');
        if ($names === []) {
            return false;
        }

        $concatenated = '';
        foreach ($names as $name) {
            $concatenated .= self::text($callback, $name);
        }

        $expected = Sign::hmacSha512Base64($concatenated, $secretKey);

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
