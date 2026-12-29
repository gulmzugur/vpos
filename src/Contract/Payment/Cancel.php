<?php

declare(strict_types=1);

namespace Vpos\Contract\Payment;

use Vpos\Payment\Money;
use Vpos\Payment\Result;

/** Voids an eligible transaction. */
interface Cancel
{
    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result;
}
