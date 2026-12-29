<?php

declare(strict_types=1);

namespace Vpos\Support;

/** Encodes digests and compares provider signatures. */
final class Sign
{
    /** Compare nonempty signatures in constant time. */
    public static function equals(string $expected, string $actual): bool
    {
        if ($expected === '' || $actual === '') {
            return false;
        }

        return hash_equals($expected, $actual);
    }

    /** Return the Base64 SHA-1 digest. */
    public static function sha1Base64(string $data): string
    {
        return base64_encode(hash('sha1', $data, true));
    }

    /** Return the Base64 SHA-256 digest. */
    public static function sha256Base64(string $data): string
    {
        return base64_encode(hash('sha256', $data, true));
    }

    /** Return the Base64 SHA-512 digest. */
    public static function sha512Base64(string $data): string
    {
        return base64_encode(hash('sha512', $data, true));
    }

    /** Return the hexadecimal SHA-1 digest. */
    public static function sha1Hex(string $data): string
    {
        return hash('sha1', $data);
    }

    /** Return the hexadecimal SHA-256 digest. */
    public static function sha256Hex(string $data): string
    {
        return hash('sha256', $data);
    }

    /** Return the hexadecimal SHA-512 digest. */
    public static function sha512Hex(string $data): string
    {
        return hash('sha512', $data);
    }

    /** Return the Base64 HMAC-SHA-256 digest. */
    public static function hmacSha256Base64(string $data, string $key): string
    {
        return base64_encode(hash_hmac('sha256', $data, $key, true));
    }

    /** Return the hexadecimal HMAC-SHA-256 digest. */
    public static function hmacSha256Hex(string $data, string $key): string
    {
        return hash_hmac('sha256', $data, $key);
    }

    /** Return the Base64 HMAC-SHA-512 digest. */
    public static function hmacSha512Base64(string $data, string $key): string
    {
        return base64_encode(hash_hmac('sha512', $data, $key, true));
    }
}
