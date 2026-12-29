<?php

declare(strict_types=1);

namespace Vpos\Contract\Payment;

use Vpos\Payment\Request;
use Vpos\Payment\Result;

/** Creates payment links for customers. */
interface Link
{
    /** Create a checkout link for the order. */
    public function link(Request $request): Result;
}
