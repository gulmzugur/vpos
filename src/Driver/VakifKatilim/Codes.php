<?php

declare(strict_types=1);

namespace Vpos\Driver\VakifKatilim;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps Vakıf Katılım error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $code, ?string $providerMessage = null): Error
    {
        $normalized = $code !== null ? trim($code) : '';

        $reason = match ($normalized) {
            '51' => Code::FUNDS,
            '54', '33' => Code::EXPIRED,
            '14', '15', '56', '82' => Code::INVALID,
            '57', '58', '61', '62', '65', '93' => Code::DENIED,
            '05', '12', '13', '30', '55', '75' => Code::HONOR,
            '04', '07', '41', '43' => Code::STOLEN,
            '91', '92', '96' => Code::UNAVAILABLE,
            'EmptyMDException', 'ThreeDError' => Code::THREEDS,
            'InvalidHash', 'HashMismatch' => Code::SIGNATURE,
            '03', 'MerchantNotFound', 'InvalidCredentials' => Code::CONFIG,
            default => Code::UNMAPPED,
        };

        return new Error(
            code: $reason,
            remote: $normalized !== '' ? $normalized : null,
            detail: $providerMessage,
        );
    }
}
