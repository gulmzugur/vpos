<?php

declare(strict_types=1);

namespace Vpos\Contract\Card;

use Vpos\Payment\Installment as Option;
use Vpos\Payment\Money;

/** Lists payment plans for a card and amount. */
interface Installment
{
    /**
     * List available installment plans for the BIN and amount.
     *
     * @return list<Option>
     */
    public function installments(string $bin, Money $amount): array;
}
