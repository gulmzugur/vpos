<?php

declare(strict_types=1);

namespace Vpos\Contract\Payment;

use Vpos\Payment\Pending;
use Vpos\Payment\Result;

/** Finishes a payment after a browser callback. */
interface Complete
{
    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result;
}
