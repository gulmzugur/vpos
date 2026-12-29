<?php

declare(strict_types=1);

namespace Vpos\Driver\Akbank;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps Akbank error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $responseCode, ?string $hostCode = null, ?string $providerMessage = null): Error
    {
        $code = $responseCode !== null ? trim($responseCode) : '';
        $host = $hostCode !== null ? trim($hostCode) : '';

        $mapped = match ($host) {
            '51' => Code::FUNDS,
            '54', '33' => Code::EXPIRED,
            '14', '15', '56', '82' => Code::INVALID,
            '57', '58', '61', '62', '65', '93' => Code::DENIED,
            '05', '12', '13', '30', '55', '75' => Code::HONOR,
            '04', '07', '41', '43' => Code::STOLEN,
            '91', '92', '96' => Code::UNAVAILABLE,
            default => self::code($code),
        };

        return new Error(
            code: $mapped,
            remote: $host !== '' ? $host : ($code !== '' ? $code : null),
            detail: $providerMessage,
        );
    }

    /** Resolve the internal error code for a provider response. */
    private static function code(string $code): Code
    {
        return match ($code) {
            'VPS-1001', 'VPS-1002', 'VPS-1003' => Code::CONFIG,
            'VPS-1004' => Code::SIGNATURE,
            default => Code::UNMAPPED,
        };
    }
}
