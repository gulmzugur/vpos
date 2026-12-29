<?php

declare(strict_types=1);

namespace Vpos\Driver\Msu;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps MSU error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $code, ?string $providerMessage = null): Error
    {
        $normalized = $code !== null ? trim($code) : '';

        $reason = match ($normalized) {
            '51', 'ERR10051' => Code::FUNDS,
            '54', '33', 'ERR10054' => Code::EXPIRED,
            '14', '56', 'ERR10010', 'ERR10011', 'ERR10012' => Code::INVALID,
            '57', '58', '61', '62', '93' => Code::DENIED,
            '05', '12', '55', 'ERR10030', 'ERR10099' => Code::HONOR,
            '41', '43' => Code::STOLEN,
            '91', '96', 'ERR10096' => Code::UNAVAILABLE,
            'ERR10100', 'ERR10101', 'ERR20001' => Code::THREEDS,
            'ERR10001', 'ERR10002', 'ERR10003', 'ERR10020' => Code::CONFIG,
            default => Code::UNMAPPED,
        };

        return new Error(
            code: $reason,
            remote: $normalized !== '' ? $normalized : null,
            detail: $providerMessage,
        );
    }
}
