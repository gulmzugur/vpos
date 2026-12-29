<?php

declare(strict_types=1);

namespace Vpos\Driver\KuveytTurk;

use Vpos\Support\Sign;

/** Handles Kuveyt Türk request and callback signatures. */
final class Signer
{
    /** Encode the password for the provider's signature format. */
    public static function hashPassword(string $password): string
    {
        return Sign::sha1Base64($password);
    }

    /** Sign the ordered transaction fields. */
    public static function hashData(
        string $merchantId,
        string $order,
        string $amount,
        string $okUrl,
        string $failUrl,
        string $username,
        string $password,
    ): string {
        $digest = self::hashPassword($password);

        return Sign::sha1Base64(
            $merchantId . $order . $amount . $okUrl . $failUrl . $username . $digest,
        );
    }

    /** Compare the received hash with the expected value. */
    public static function verifyHash(
        string $expectedHash,
        string $receivedHash,
    ): bool {
        return Sign::equals($expectedHash, $receivedHash);
    }
}
