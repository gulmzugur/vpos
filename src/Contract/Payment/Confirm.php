<?php

declare(strict_types=1);

namespace Vpos\Contract\Payment;

use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Result;

/** Reconciles an incoming transfer with a pending payment. */
interface Confirm
{
    /** Compare the received amount with the pending transfer. */
    public function confirm(Pending $pending, Money $received): Result;
}
