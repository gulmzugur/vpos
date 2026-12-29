<?php

declare(strict_types=1);

namespace Vpos\Driver\Lidio;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps Lidio error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $code, ?string $providerMessage = null): Error
    {
        $normalized = $code !== null ? trim($code) : '';

        $reason = match ($normalized) {
            '51', 'InsufficientMerchantBalance' => Code::FUNDS,
            '54', '33' => Code::EXPIRED,
            '14', '56', 'CardNotFound', 'CVVRequired' => Code::INVALID,
            '57', '58', '61', '62', '93', 'NotSupportedforBank', 'NotSupportedforForeignCard', 'NotSupportedforNotOnUs' => Code::DENIED,
            '05', '12', '55', 'Refused', 'DuplicateOrderId', 'DuplicateRequest' => Code::HONOR,
            '41', '43' => Code::STOLEN,
            '91', '96', 'SystemError' => Code::UNAVAILABLE,
            'ThreeDValidationFailed', '3DFailed', '0', '5', '6', '7', '8', '9' => Code::THREEDS,
            'InvalidCredential', 'InvalidParameter', 'InvalidReturnURL', 'InvalidBankPosId', 'ModeNotSupported' => Code::CONFIG,
            default => Code::UNMAPPED,
        };

        return new Error(
            code: $reason,
            remote: $normalized !== '' ? $normalized : null,
            detail: $providerMessage,
        );
    }
}
