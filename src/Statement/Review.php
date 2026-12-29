<?php

declare(strict_types=1);

namespace Vpos\Statement;

use Vpos\Payment\Pending;

/** A transaction requiring review and its possible payment match. */
final readonly class Review
{
    /** Record why this transaction requires manual review. */
    public function __construct(
        public Transaction $transaction,
        public string $reason,
        public ?Pending $candidate = null,
    ) {
    }
}
