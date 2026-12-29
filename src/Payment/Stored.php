<?php

declare(strict_types=1);

namespace Vpos\Payment;

use Vpos\Enum\Scheme;

/** Provider token and display details for a saved card. */
final readonly class Stored
{
    /** Associate a provider token with its customer and card metadata. */
    public function __construct(
        public string $token,
        public string $customer,
        public ?string $last = null,
        public ?string $bin = null,
        public Scheme $scheme = Scheme::UNKNOWN,
        public ?string $alias = null,
    ) {
    }
}
