<?php

declare(strict_types=1);

namespace Vpos\Enum;

/** Possible outcomes of a payment operation. */
enum Status: string
{
    case PAID = 'paid';
    case AUTHORIZED = 'authorized';
    case ACTION = 'action';
    case PENDING = 'pending';
    case DECLINED = 'declined';
    case FAILED = 'failed';
    case UNKNOWN = 'unknown';
    case CANCELLED = 'cancelled';
    case REFUNDED = 'refunded';
    case PARTIAL = 'partial';
}
