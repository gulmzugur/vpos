<?php

declare(strict_types=1);

namespace Vpos\Payment;

use Vpos\Enum\Scheme;

/** Issuer and card details returned by a BIN lookup. */
final readonly class Bin
{
    /** Capture issuer, scheme and authentication requirements. */
    public function __construct(
        public string $bin,
        public ?string $bankName = null,
        public ?string $bankCode = null,
        public ?string $cardFamily = null,
        public ?string $cardType = null,
        public Scheme $scheme = Scheme::UNKNOWN,
        public bool $commercial = false,
        public bool $force3d = false,
    ) {
    }
}
