<?php

declare(strict_types=1);

namespace Vpos\Driver\CcPayment;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps CCPayment error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $code, ?string $providerMessage = null): Error
    {
        $normalized = $code !== null ? trim($code) : '';

        $reason = match ($normalized) {
            '51', '68' => Code::FUNDS,
            '54', '33' => Code::EXPIRED,
            '14', '56', '67' => Code::INVALID,
            '57', '58', '61', '62', '93' => Code::DENIED,
            '05', '12', '55', '69' => Code::HONOR,
            '41', '43' => Code::STOLEN,
            '91', '96' => Code::UNAVAILABLE,
            '30', '31', '32', '66' => Code::CONFIG,
            default => Code::UNMAPPED,
        };

        return new Error(
            code: $reason,
            remote: $normalized !== '' ? $normalized : null,
            detail: $providerMessage,
        );
    }
}
