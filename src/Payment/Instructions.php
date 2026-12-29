<?php

declare(strict_types=1);

namespace Vpos\Payment;

use DateTimeImmutable;

/** Transfer instructions, eligible accounts and payment deadline. */
final readonly class Instructions
{
    /**
     * Associate the transfer reference with its destination accounts.
     *
     * @param list<Account> $accounts
     */
    public function __construct(
        public string $text,
        public array $accounts,
        public string $reference,
        public ?DateTimeImmutable $expires = null,
    ) {
    }

    /** Escape the instructions and preserve line breaks in HTML. */
    public function html(): string
    {
        return nl2br(htmlspecialchars($this->text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
    }
}
