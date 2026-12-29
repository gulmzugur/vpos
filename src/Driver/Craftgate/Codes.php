<?php

declare(strict_types=1);

namespace Vpos\Driver\Craftgate;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps Craftgate error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $code, ?string $providerMessage = null): Error
    {
        $normalized = $code !== null ? trim($code) : '';

        $reason = match ($normalized) {
            '10051', '51' => Code::FUNDS,
            '10054', '54', '33' => Code::EXPIRED,
            '10014', '14', '56', '10084' => Code::INVALID,
            '10057', '10058', '57', '58', '61', '62', '93' => Code::DENIED,
            '10005', '05', '12', '55' => Code::HONOR,
            '10041', '10043', '41', '43' => Code::STOLEN,
            '10091', '10096', '91', '96' => Code::UNAVAILABLE,
            '0', '5', '6', '7', '8', '9', '3D_FAIL' => Code::THREEDS,
            '401', '403', '1000' => Code::CONFIG,
            default => Code::UNMAPPED,
        };

        return new Error(
            code: $reason,
            remote: $normalized !== '' ? $normalized : null,
            detail: $providerMessage,
        );
    }
}
