<?php

declare(strict_types=1);

namespace Vpos\Driver\Moka;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps Moka United error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $code, ?string $providerMessage = null): Error
    {
        $normalized = $code !== null ? trim($code) : '';

        $reason = match ($normalized) {
            '001', '51', 'PaymentDealer.DoDirectPayment.InsufficientFunds' => Code::FUNDS,
            '54', '33', 'PaymentDealer.CheckCardInfo.InvalidExpirationDate' => Code::EXPIRED,
            '14', '56', 'PaymentDealer.CheckCardInfo.InvalidCardNumber', 'PaymentDealer.CheckCardInfo.InvalidCvc' => Code::INVALID,
            '57', '58', '61', '62', '93' => Code::DENIED,
            '05', '12', '55', 'PaymentDealer.DoDirectPayment.BankError' => Code::HONOR,
            '41', '43' => Code::STOLEN,
            '91', '96', 'EX' => Code::UNAVAILABLE,
            'PaymentDealer.DoDirectPaymentThreeD.ThreeDError', '3D_FAIL' => Code::THREEDS,
            'PaymentDealer.CheckDealerPaymentLimits.DailyDealerLimitExceeded',
            'PaymentDealer.CheckPaymentDealerAuthentication.InvalidAccount' => Code::CONFIG,
            default => Code::UNMAPPED,
        };

        return new Error(
            code: $reason,
            remote: $normalized !== '' ? $normalized : null,
            detail: $providerMessage,
        );
    }
}
