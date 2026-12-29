<?php

declare(strict_types=1);

namespace Vpos\Driver\Param;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps Param error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $code, ?string $providerMessage = null): Error
    {
        $normalized = $code !== null ? trim($code) : '';

        $reason = match ($normalized) {
            '51', '-101' => Code::FUNDS,
            '54', '33' => Code::EXPIRED,
            '14', '56', '-102' => Code::INVALID,
            '57', '58', '61', '62', '93' => Code::DENIED,
            '05', '12', '55', '-100' => Code::HONOR,
            '41', '43' => Code::STOLEN,
            '91', '96', '-99' => Code::UNAVAILABLE,
            '0', '5', '6', '7', '8', '9' => Code::THREEDS,
            '-1', '-103', '-104' => Code::CONFIG,
            default => Code::UNMAPPED,
        };

        return new Error(
            code: $reason,
            remote: $normalized !== '' ? $normalized : null,
            detail: $providerMessage,
        );
    }
}
