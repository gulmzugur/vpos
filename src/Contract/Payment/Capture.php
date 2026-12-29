<?php

declare(strict_types=1);

namespace Vpos\Contract\Payment;

use Vpos\Payment\Money;
use Vpos\Payment\Result;

/** Collects funds from a prior authorization. */
interface Capture
{
    /** Collect all or part of an authorized amount. */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result;
}
