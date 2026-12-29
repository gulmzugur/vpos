<?php

declare(strict_types=1);

namespace Vpos\Driver\PayTr;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps PayTR error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $code, ?string $providerMessage = null): Error
    {
        $normalized = $code !== null ? trim($code) : '';

        $reason = match ($normalized) {
            '1', '51' => Code::FUNDS,
            '54', '33' => Code::EXPIRED,
            '14', '56', '6' => Code::INVALID,
            '57', '58', '61', '62', '93' => Code::DENIED,
            '0', '05', '12', '55' => Code::HONOR,
            '41', '43', '7' => Code::STOLEN,
            '91', '96', '9' => Code::UNAVAILABLE,
            '2', '3' => Code::THREEDS,
            '10', '11' => Code::CONFIG,
            default => Code::UNMAPPED,
        };

        return new Error(
            code: $reason,
            remote: $normalized !== '' ? $normalized : null,
            detail: $providerMessage,
        );
    }
}
