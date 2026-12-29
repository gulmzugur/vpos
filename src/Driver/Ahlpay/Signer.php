<?php

declare(strict_types=1);

namespace Vpos\Driver\Ahlpay;

use Vpos\Support\Sign;

/** Handles Ahlpay request and callback signatures. */
final class Signer
{
    /** Compute the provider's request hash. */
    public static function hash(
        string $storeKey,
        string $rnd,
        string $orderId,
        string $totalAmount,
        string $merchantId,
    ): string {
        $plain = $storeKey . $rnd . $orderId . $totalAmount . $merchantId;
        $utf16le = mb_convert_encoding($plain, 'UTF-16LE', 'UTF-8');

        return strtoupper(hash('sha512', $utf16le));
    }

    /** Compare the received hash with the expected value. */
    public static function verifyHash(
        string $received,
        string $storeKey,
        string $rnd,
        string $orderId,
        string $totalAmount,
        string $merchantId,
    ): bool {
        if ($received === '') {
            return false;
        }

        $expected = self::hash($storeKey, $rnd, $orderId, $totalAmount, $merchantId);

        return Sign::equals(strtoupper($expected), strtoupper($received));
    }
}
