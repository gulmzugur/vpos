<?php

declare(strict_types=1);

namespace Vpos\Driver\PayFlex;

use Vpos\Enum\Code;
use Vpos\Payment\Error;

/** Maps PayFlex error codes to payment errors. */
final class Codes
{
    /** Translate a provider failure into a payment error. */
    public static function map(?string $code, ?string $providerMessage = null): Error
    {
        $normalized = $code !== null ? trim($code) : '';

        $reason = match ($normalized) {
            '0051', '51', '0315' => Code::FUNDS,
            '0054', '54', '0033' => Code::EXPIRED,
            '0014', '14', '0015', '0056', '0312', '1050', '1051', '1052' => Code::INVALID,
            '0057', '57', '0058', '0061', '0062', '0065', '0093', '0975' => Code::DENIED,
            '0005', '05', '0012', '0055', '0075', '0089', '0973' => Code::HONOR,
            '0004', '0007', '0034', '0041', '0043', '0059', '0381', '0382' => Code::STOLEN,
            '0091', '0092', '0096', '1001' => Code::UNAVAILABLE,
            '0400', '0580', '0581', '0582', '0981' => Code::THREEDS,
            '0003', '0030', '0962', '0963', '0985' => Code::CONFIG,
            default => Code::UNMAPPED,
        };

        return new Error(
            code: $reason,
            remote: $normalized !== '' ? $normalized : null,
            detail: $providerMessage,
        );
    }
}
