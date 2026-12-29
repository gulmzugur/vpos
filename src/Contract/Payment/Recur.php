<?php

declare(strict_types=1);

namespace Vpos\Contract\Payment;

use Vpos\Payment\Request;
use Vpos\Payment\Result;

/** Charges a previously stored payment method. */
interface Recur
{
    /** Charge a stored payment method. */
    public function recur(Request $request): Result;
}
