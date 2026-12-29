<?php

declare(strict_types=1);

namespace Vpos\Contract\Payment;

use Vpos\Payment\Result;

/** Retrieves the current status of an order. */
interface Query
{
    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result;
}
