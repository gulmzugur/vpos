<?php

declare(strict_types=1);

namespace Vpos\Contract\Payment;

use Vpos\Payment\Money;
use Vpos\Payment\Result;

/** Returns funds from a completed payment. */
interface Refund
{
    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result;
}
