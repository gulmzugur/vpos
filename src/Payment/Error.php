<?php

declare(strict_types=1);

namespace Vpos\Payment;

use Vpos\Enum\Code;

/** Customer-facing error with optional provider diagnostics. */
final readonly class Error
{
    /** Apply the default message and retry policy unless overridden. */
    public function __construct(
        public Code $code,
        public ?string $remote = null,
        public ?string $detail = null,
        ?string $message = null,
        ?bool $retry = null,
    ) {
        $this->message = $message ?? $code->message();
        $this->retry = $retry ?? $code->retry();
    }

    public string $message;
    public bool $retry;
}
