<?php

declare(strict_types=1);

namespace Vpos\Driver\Iyzico;

use Vpos\Support\Sign;

/** Handles iyzico request and callback signatures. */
final class Signer
{
    /** Build the authorization header for the request. */
    public static function authorizationHeader(
        string $apiKey,
        string $secretKey,
        string $uriPath,
        string $requestBody,
        string $randomKey,
    ): string {
        $signature = Sign::hmacSha256Hex($randomKey . $uriPath . $requestBody, $secretKey);
        $authorization = sprintf('apiKey:%s&randomKey:%s&signature:%s', $apiKey, $randomKey, $signature);

        return 'IYZWSv2 ' . base64_encode($authorization);
    }

    /**
     * Validate the 3D Secure callback signature.
     *
     * @param array<string, mixed> $callback
     */
    public static function verify3DCallback(array $callback, string $secretKey): bool
    {
        $received = self::text($callback, 'signature');
        if ($received === '') {
            return false;
        }

        $input = implode(':', [
            self::text($callback, 'conversationData'),
            self::text($callback, 'conversationId'),
            self::text($callback, 'mdStatus'),
            self::text($callback, 'paymentId'),
            self::text($callback, 'status'),
        ]);

        $expected = Sign::hmacSha256Hex($input, $secretKey);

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
