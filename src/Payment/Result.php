<?php

declare(strict_types=1);

namespace Vpos\Payment;

use Vpos\Enum\Status;

/** Payment outcome and any action needed to continue. */
final readonly class Result
{
    /**
     * Capture the outcome, provider references and optional next step.
     *
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public Status $status,
        public string $order,
        public ?Money $amount = null,
        public ?string $transaction = null,
        public ?string $auth = null,
        public ?string $reference = null,
        public ?Pending $pending = null,
        public ?Action $action = null,
        public ?Instructions $instructions = null,
        public ?Error $error = null,
        public array $raw = [],
    ) {
    }

    /** Check whether the payment was collected. */
    public function paid(): bool
    {
        return $this->status === Status::PAID;
    }

    /** Check whether funds were authorized without capture. */
    public function authorized(): bool
    {
        return $this->status === Status::AUTHORIZED;
    }

    /** Check whether the customer must take another action. */
    public function redirect(): bool
    {
        return $this->status === Status::ACTION;
    }

    /** Check whether the payment is awaiting confirmation. */
    public function pending(): bool
    {
        return $this->status === Status::PENDING;
    }

    /** Check whether the provider declined the payment. */
    public function declined(): bool
    {
        return $this->status === Status::DECLINED;
    }

    /** Check whether the operation failed. */
    public function failed(): bool
    {
        return $this->status === Status::FAILED;
    }

    /** Check whether the provider outcome is uncertain. */
    public function unknown(): bool
    {
        return $this->status === Status::UNKNOWN;
    }
}
