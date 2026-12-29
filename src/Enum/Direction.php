<?php

declare(strict_types=1);

namespace Vpos\Enum;

/** Indicates whether funds entered or left an account. */
enum Direction: string
{
    case CREDIT = 'credit';
    case DEBIT = 'debit';
}
