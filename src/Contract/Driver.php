<?php

declare(strict_types=1);

namespace Vpos\Contract;

use Vpos\Config\Manifest;
use Vpos\Payment\Request;
use Vpos\Payment\Result;

/** Minimum contract for initiating payments. */
interface Driver
{
    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest;

    /** Start a payment and return its outcome or next action. */
    public function pay(Request $request): Result;
}
