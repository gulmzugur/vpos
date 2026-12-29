<?php

declare(strict_types=1);

namespace Vpos\Statement;

/** Matched transfers and transactions requiring review. */
final readonly class Report
{
    /**
     * Separate exact matches from entries requiring review.
     *
     * @param list<Matched> $matched
     * @param list<Review> $review
     */
    public function __construct(
        public array $matched,
        public array $review,
    ) {
    }
}
