<?php

declare(strict_types=1);

namespace Vpos\Enum;

/** Operations and payment flows advertised by a driver. */
enum Capability: string
{
    case THREEDS = 'threeds';
    case THREEDPAY = 'threedpay';
    case THREEDHOST = 'threedhost';
    case NONSECURE = 'nonsecure';
    case PREAUTH = 'preauth';
    case CAPTURE = 'capture';
    case CANCEL = 'cancel';
    case REFUND = 'refund';
    case PARTIAL = 'partial';
    case QUERY = 'query';
    case INSTALLMENTS = 'installments';
    case BIN = 'bin';
    case STORE = 'store';
    case RECUR = 'recur';
    case LINK = 'link';
    case WEBHOOK = 'webhook';
    case MANUAL = 'manual';
    case HOSTED = 'hosted';
}
