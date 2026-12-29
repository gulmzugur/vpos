<?php

declare(strict_types=1);

namespace Vpos\Driver\Tami;

use Vpos\Support\Sign;

/** Handles Tami request and callback signatures. */
final class Signer
{
    /** Generate the PG-Auth-Token header value. */
    public static function authToken(string $merchantNumber, string $terminalNumber, string $secretKey): string
    {
        $hash = Sign::sha256Base64($merchantNumber . $terminalNumber . $secretKey);

        return $merchantNumber . ':' . $terminalNumber . ':' . $hash;
    }

    /**
     * Sign the payment body with the configured JWK.
     *
     * @param array<string, mixed> $body
     */
    public static function jwkSignature(array $body, string $kidValue, string $kValue): string
    {
        $header = json_encode([
            'alg' => 'HS512',
            'typ' => 'JWT',
            'kidValue' => $kidValue,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $encoded = base64_encode($header);
        $content = base64_encode($json);
        $input = $encoded . '.' . $content;

        $key = self::key($kValue);
        $signature = Sign::hmacSha512Base64($input, $key);

        return $input . '.' . $signature;
    }

    /** Verify the token signature with the configured key. */
    public static function verifyJwkToken(string $jwt, string $kValue): bool
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            return false;
        }

        $input = $parts[0] . '.' . $parts[1];
        $key = self::key($kValue);
        $expected = Sign::hmacSha512Base64($input, $key);

        return Sign::equals($expected, $parts[2]);
    }

    /**
     * Wrap an HS512 JWS in a direct A256GCM JWE for API v4.
     *
     * @param array<string, mixed> $body
     * @throws \RuntimeException If request encryption fails.
     */
    public static function createSignedRequest(
        array $body,
        string $merchantNumber,
        string $terminalNumber,
        string $kidValue,
        string $kValue,
        ?int $now = null,
    ): string {
        $secret = self::key($kValue);
        $ts = $now ?? time();

        $header = self::base64UrlEncode(json_encode([
            'alg' => 'HS512',
            'kid' => $kidValue,
            'typ' => 'JWT',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $payload = self::base64UrlEncode(json_encode([
            'iss' => $merchantNumber . ':' . $terminalNumber,
            'aud' => 'tami',
            'jti' => self::uuid(),
            'iat' => $ts,
            'nbf' => $ts,
            'exp' => $ts + 600,
            'tami:body' => $body,
            'tami:apiVersion' => 'v4',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $input = $header . '.' . $payload;
        $signature = self::base64UrlEncode(hash_hmac('sha512', $input, $secret, true));
        $inner = $input . '.' . $signature;

        $encryption = self::base64UrlEncode(json_encode([
            'alg' => 'dir',
            'enc' => 'A256GCM',
            'cty' => 'JWT',
        ], JSON_THROW_ON_ERROR));

        $key = hash('sha256', $secret, true);
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($inner, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $encryption, 16);
        if (!is_string($ciphertext)) {
            throw new \RuntimeException('Tami v4 signedRequest şifrelenemedi.');
        }

        return $encryption . '..' . self::base64UrlEncode($iv) . '.' . self::base64UrlEncode($ciphertext) . '.' . self::base64UrlEncode($tag);
    }

    /**
     * Verify the JWS signature and audience before reading tami:body.
     *
     * @return array<string, mixed>|null
     */
    public static function verifySignedResponse(
        string $signedResponse,
        string $merchantNumber,
        string $terminalNumber,
        string $kValue,
    ): ?array {
        $parts = explode('.', $signedResponse);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            return null;
        }

        $key = self::key($kValue);
        $input = $parts[0] . '.' . $parts[1];
        $expected = self::base64UrlEncode(hash_hmac('sha512', $input, $key, true));

        if (!Sign::equals($expected, $parts[2])) {
            return null;
        }

        $raw = self::decode($parts[1]);
        if ($raw === null) {
            return null;
        }

        try {
            $claims = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($claims)) {
            return null;
        }

        $audience = $merchantNumber . ':' . $terminalNumber;
        if (!isset($claims['aud']) || !is_string($claims['aud']) || !Sign::equals($audience, $claims['aud'])) {
            return null;
        }

        if (!isset($claims['tami:body']) || !is_array($claims['tami:body'])) {
            return null;
        }

        /** @var array<string, mixed> $body */
        $body = $claims['tami:body'];

        return $body;
    }

    /** Encode bytes as unpadded base64url. */
    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** Decode a base64url value or return null on invalid input. */
    private static function decode(string $encoded): ?string
    {
        $b64 = strtr($encoded, '-_', '+/');
        $rem = strlen($b64) % 4;
        if ($rem === 2) {
            $b64 .= '==';
        } elseif ($rem === 3) {
            $b64 .= '=';
        }

        $decoded = base64_decode($b64, true);

        return $decoded !== false ? $decoded : null;
    }

    /** Generate a version 4 UUID for the request. */
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** Decode the configured signing key. */
    private static function key(string $encoded): string
    {
        return self::decode($encoded) ?? $encoded;
    }
}
