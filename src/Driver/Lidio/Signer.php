<?php

declare(strict_types=1);

namespace Vpos\Driver\Lidio;

use Vpos\Support\Sign;

/** Handles Lidio request and callback signatures. */
final class Signer
{
    /** Compute the expected return signature. */
    public static function returnHash(
        string $orderId,
        string $merchantKey,
        string $totalAmount,
        string $result,
        string $customerIdentifier,
    ): string {
        $plain = implode(':', [$orderId, $merchantKey, $totalAmount, $result, $customerIdentifier]);

        return Sign::sha256Base64($plain);
    }

    /**
     * Validate the signature on the browser return.
     *
     * @param array<string, mixed> $callback
     */
    public static function verifyReturnHash(
        array $callback,
        string $merchantKey,
        string $customerIdentifier,
    ): bool {
        $received = self::text($callback, 'Hash');
        if ($received === '') {
            return false;
        }

        $expected = self::returnHash(
            self::text($callback, 'OrderId'),
            $merchantKey,
            self::text($callback, 'TotalAmount'),
            self::text($callback, 'Result'),
            $customerIdentifier,
        );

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
