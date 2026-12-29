<?php

declare(strict_types=1);

namespace Vpos\Enum;

/** Card networks recognized by the package. */
enum Scheme: string
{
    case TROY = 'troy';
    case VISA = 'visa';
    case MASTERCARD = 'mastercard';
    case AMEX = 'amex';
    case DISCOVER = 'discover';
    case UNIONPAY = 'unionpay';
    case DINERS = 'diners';
    case JCB = 'jcb';
    case UNKNOWN = 'unknown';
}
