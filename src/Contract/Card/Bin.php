<?php

declare(strict_types=1);

namespace Vpos\Contract\Card;

use Vpos\Payment\Bin as Info;

/** Looks up the issuer and network of a card. */
interface Bin
{
    /** Look up issuer and card details for a BIN. */
    public function bin(string $bin): ?Info;
}
