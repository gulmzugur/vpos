<?php

declare(strict_types=1);

namespace Vpos\Statement;

use DateTimeImmutable;
use Vpos\Enum\Direction;
use Vpos\Payment\Money;
use Vpos\Support\Iban;

/** Bank ledger entry with a key for duplicate detection. */
final readonly class Transaction
{
    public string $iban;

    /**
     * Normalize the account IBAN and retain the source details.
     *
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public string $key,
        string $iban,
        public Direction $direction,
        public Money $amount,
        public DateTimeImmutable $date,
        public string $description,
        public ?string $sender = null,
        public ?string $from = null,
        public array $raw = [],
    ) {
        $this->iban = Iban::normalize($iban);
    }
}
