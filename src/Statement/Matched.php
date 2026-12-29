<?php

declare(strict_types=1);

namespace Vpos\Statement;

use Vpos\Payment\Pending;

/** A bank credit matched to one pending payment. */
final readonly class Matched
{
    /** Pair a pending payment with its matching credit. */
    public function __construct(
        public Pending $pending,
        public Transaction $transaction,
    ) {
    }
}
