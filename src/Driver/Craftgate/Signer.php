<?php

declare(strict_types=1);

namespace Vpos\Driver\Craftgate;

use Vpos\Support\Sign;

/** Handles Craftgate request and callback signatures. */
final class Signer
{
    /** Sign the outgoing API request. */
    public static function requestSignature(
        string $baseUrl,
        string $path,
        string $apiKey,
        string $secretKey,
        string $randomString,
        string $bodyJson = '',
    ): string {
        $plain = rtrim($baseUrl, '/')
            . urldecode('/' . ltrim($path, '/'))
            . $apiKey
            . $secretKey
            . $randomString
            . $bodyJson;

        return Sign::sha256Base64($plain);
    }

    /**
     * Authenticate a webhook notification.
     *
     * @param array<string, mixed> $webhookData
     */
    public static function verifyWebhook(string $merchantHookKey, string $incomingSignature, array $webhookData): bool
    {
        if ($merchantHookKey === '' || $incomingSignature === '') {
            return false;
        }

        $plain = self::text($webhookData, 'eventType')
            . self::text($webhookData, 'eventTimestamp')
            . self::text($webhookData, 'status')
            . self::text($webhookData, 'payloadId');

        $expected = Sign::hmacSha256Base64($plain, $merchantHookKey);

        return Sign::equals($expected, $incomingSignature);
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
