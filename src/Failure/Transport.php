<?php

declare(strict_types=1);

namespace Vpos\Failure;

use Throwable;

/** Network failure with timeout and delivery indicators. */
final class Transport extends Failure
{
    /** Record whether the request timed out or may have been sent. */
    public function __construct(
        string $message,
        public readonly bool $timeout = false,
        public readonly bool $sent = false,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
