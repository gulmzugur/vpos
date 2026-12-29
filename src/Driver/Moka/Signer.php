<?php

declare(strict_types=1);

namespace Vpos\Driver\Moka;

use Vpos\Support\Sign;

/** Handles Moka United request and callback signatures. */
final class Signer
{
    /** Build the dealer authentication key. */
    public static function checkKey(string $dealerCode, string $username, string $password): string
    {
        return hash('sha256', $dealerCode . 'MK' . $username . 'PD' . $password);
    }

    /** Validate the signature on the browser return. */
    public static function verifyReturnHash(string $codeForHash, string $receivedHash, bool $isSuccessful): bool
    {
        if ($codeForHash === '' || $receivedHash === '') {
            return false;
        }

        $expected = hash('sha256', $codeForHash . ($isSuccessful ? 'T' : 'F'));

        return Sign::equals(strtolower($expected), strtolower($receivedHash));
    }
}
