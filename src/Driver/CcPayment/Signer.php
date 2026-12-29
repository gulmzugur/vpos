<?php

declare(strict_types=1);

namespace Vpos\Driver\CcPayment;

use RuntimeException;

/** Handles CCPayment request and callback signatures. */
final class Signer
{
    /**
     * Encrypt the transaction fields for the provider.
     *
     * @throws RuntimeException If encryption fails.
     */
    public static function encrypt(string $plainText, string $appSecret): string
    {
        $iv = substr(sha1(bin2hex(random_bytes(8))), 0, 16);
        $salt = substr(sha1(bin2hex(random_bytes(8))), 0, 4);
        $password = sha1($appSecret);
        $key = substr(hash('sha256', $password . $salt), 0, 32);

        $encrypted = openssl_encrypt($plainText, 'aes-256-cbc', $key, 0, $iv);
        if (!is_string($encrypted)) {
            throw new RuntimeException('CCPayment hash_key şifrelenemedi.');
        }

        return str_replace('/', '__', $iv . ':' . $salt . ':' . $encrypted);
    }

    /**
     * Decode the encrypted callback fields.
     *
     * @return list<string>
     */
    public static function decrypt(string $hashKey, string $appSecret): array
    {
        if (trim($hashKey) === '') {
            return [];
        }

        $restored = str_replace('__', '/', $hashKey);
        $parts = explode(':', $restored, 3);
        if (count($parts) !== 3) {
            return [];
        }

        [$iv, $salt, $cipher] = $parts;
        if (strlen($iv) !== 16 || $salt === '' || $cipher === '') {
            return [];
        }

        $password = sha1($appSecret);
        $key = substr(hash('sha256', $password . $salt), 0, 32);

        $decrypted = openssl_decrypt($cipher, 'aes-256-cbc', $key, 0, $iv);
        if (!is_string($decrypted) || $decrypted === '') {
            return [];
        }

        return explode('|', $decrypted);
    }
}
