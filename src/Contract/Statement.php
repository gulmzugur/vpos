<?php

declare(strict_types=1);

namespace Vpos\Contract;

use DateTimeImmutable;
use Vpos\Payment\Account;
use Vpos\Statement\Transaction;

/** Supplies transactions for an account and date range. */
interface Statement
{
    /**
     * Retrieve account activity for the requested date range.
     *
     * @return iterable<Transaction>
     */
    public function transactions(Account $account, DateTimeImmutable $from, DateTimeImmutable $to): iterable;
}
