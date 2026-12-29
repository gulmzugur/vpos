<?php

declare(strict_types=1);

namespace Vpos\Driver\Iyzico;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps iyzico error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $errorCode, ?string $errorGroup = null, ?string $providerMessage = null): Error
    {
        $code = $errorCode !== null ? trim($errorCode) : '';
        $group = $errorGroup !== null ? strtoupper(trim($errorGroup)) : '';

        $mapped = match ($group) {
            'NOT_SUFFICIENT_FUNDS' => Code::FUNDS,
            'EXPIRED_CARD' => Code::EXPIRED,
            'INVALID_CVC2', 'INVALID_CVC2_LENGTH', 'INVALID_CARD_NUMBER', 'INVALID_EXPIRE_YEAR_MONTH' => Code::INVALID,
            'NOT_PERMITTED_TO_CARD', 'NOT_PERMITTED_TO_TERMINAL', 'NOT_PERMITTED_TO_FOREIGN_CARD', 'RESTRICTED_BY_LAW' => Code::DENIED,
            'DO_NOT_HONOUR', 'GENERAL_ERROR', 'INVALID_TRANSACTION' => Code::HONOR,
            'LOST_CARD', 'STOLEN_CARD', 'PICKUP_CARD', 'FRAUD_SUSPECT' => Code::STOLEN,
            'SYSTEM_ERROR', 'ISSUER_OR_SWITCH_INOPERATIVE', 'TIMEOUT' => Code::UNAVAILABLE,
            'THREE_DS_AUTH_FAILED', 'NOT_VERIFIED_BY_3DS' => Code::THREEDS,
            'INVALID_SIGNATURE', 'SIGNATURE_MISMATCH' => Code::SIGNATURE,
            'UNAUTHORIZED', 'INVALID_API_KEY' => Code::CONFIG,
            default => self::code($code),
        };

        return new Error(
            code: $mapped,
            remote: $code !== '' ? $code : ($group !== '' ? $group : null),
            detail: $providerMessage,
        );
    }

    /** Resolve the internal error code for a provider response. */
    private static function code(string $code): Code
    {
        return match ($code) {
            '10051' => Code::FUNDS,
            '10054' => Code::EXPIRED,
            '10014', '10084' => Code::INVALID,
            '10057', '10058', '10061', '10062', '10093' => Code::DENIED,
            '10005', '10012' => Code::HONOR,
            '10041', '10043' => Code::STOLEN,
            '10096', '10091' => Code::UNAVAILABLE,
            '1001', '1002' => Code::CONFIG,
            default => Code::UNMAPPED,
        };
    }
}
