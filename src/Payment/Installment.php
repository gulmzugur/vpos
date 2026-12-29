<?php

declare(strict_types=1);

namespace Vpos\Payment;

/** Payment plan with the total and per-installment amounts. */
final readonly class Installment
{
    /** Record the installment amounts and optional card program. */
    public function __construct(
        public int $count,
        public Money $total,
        public Money $each,
        public ?string $program = null,
    ) {
    }
}
