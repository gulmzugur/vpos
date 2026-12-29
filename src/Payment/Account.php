<?php

declare(strict_types=1);

namespace Vpos\Payment;

use Vpos\Enum\Currency;
use Vpos\Failure\Config;
use Vpos\Support\Iban;

/** Destination account for bank transfer payments. */
final readonly class Account
{
    public string $iban;

    /**
     * Validate the account and normalize its IBAN.
     *
     * @throws Config If the account details or IBAN are invalid.
     */
    public function __construct(
        public string $id,
        public string $bank,
        public string $holder,
        string $iban,
        public Currency $currency,
        public bool $active = true,
        public ?string $instructions = null,
    ) {
        if ($id === '' || $bank === '' || $holder === '') {
            throw new Config('Banka hesabı için id, banka adı ve hesap sahibi zorunludur.');
        }

        $normalized = Iban::normalize($iban);
        if (!Iban::valid($normalized)) {
            throw new Config(sprintf('Geçersiz IBAN: "%s".', $iban));
        }

        $this->iban = $normalized;
    }
}
