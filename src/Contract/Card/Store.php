<?php

declare(strict_types=1);

namespace Vpos\Contract\Card;

use Vpos\Payment\Card;
use Vpos\Payment\Stored;

/** Manages saved card tokens for a customer. */
interface Store
{
    /** Tokenize a customer's card with the provider. */
    public function store(Card $card, string $customerReference): Stored;

    /** Remove a saved card from the customer's account. */
    public function forget(string $cardToken, string $customerReference): bool;
}
