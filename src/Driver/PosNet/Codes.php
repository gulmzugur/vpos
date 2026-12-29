<?php

declare(strict_types=1);

namespace Vpos\Driver\PosNet;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps PosNet error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $code, ?string $providerMessage = null): Error
    {
        $normalized = $code !== null ? trim($code) : '';

        $reason = match ($normalized) {
            '0051', '51', '0173' => Code::FUNDS,
            '0054', '54', '0033' => Code::EXPIRED,
            '0014', '14', '0110', '0124', '0148' => Code::INVALID,
            '0057', '57', '0058', '0061', '0062', '0093' => Code::DENIED,
            '0005', '05', '0012', '0055' => Code::HONOR,
            '0004', '0007', '0041', '0043', '41', '43' => Code::STOLEN,
            '0091', '0092', '0096', '91', '96' => Code::UNAVAILABLE,
            '0003', '0100', '0129', '0213' => Code::CONFIG,
            default => Code::UNMAPPED,
        };

        return new Error(
            code: $reason,
            remote: $normalized !== '' ? $normalized : null,
            detail: $providerMessage,
        );
    }
}
