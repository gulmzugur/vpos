<?php

declare(strict_types=1);

namespace Vpos\Driver\PosNet;

use Vpos\Support\Sign;

/** Handles PosNet request and callback signatures. */
final class Signer
{
    /** Derive the terminal digest used by the MAC. */
    public static function firstHash(string $encKey, string $terminalId): string
    {
        return Sign::sha256Base64($encKey . ';' . $terminalId);
    }

    /** Build the transaction authentication code. */
    public static function requestMac(
        string $xid,
        string $amount,
        string $currencyCode,
        string $merchantId,
        string $terminalId,
        string $encKey,
    ): string {
        $digest = self::firstHash($encKey, $terminalId);

        return Sign::sha256Base64(implode(';', [
            $xid,
            $amount,
            $currencyCode,
            $merchantId,
            $digest,
        ]));
    }

    /** Verify the authentication code on the resolution response. */
    public static function verifyResolveMac(
        string $mdStatus,
        string $xid,
        string $amount,
        string $currencyCode,
        string $merchantId,
        string $terminalId,
        string $encKey,
        string $receivedMac,
    ): bool {
        $digest = self::firstHash($encKey, $terminalId);
        $expected = Sign::sha256Base64(implode(';', [
            $mdStatus,
            $xid,
            $amount,
            $currencyCode,
            $merchantId,
            $digest,
        ]));

        return Sign::equals($expected, $receivedMac);
    }
}
