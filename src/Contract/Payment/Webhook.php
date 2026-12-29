<?php

declare(strict_types=1);

namespace Vpos\Contract\Payment;

use Vpos\Payment\Result;

/** Processes notifications sent by a provider. */
interface Webhook
{
    /**
     * Process a provider notification with its original headers.
     *
     * @param array<string, string> $headers
     */
    public function webhook(string $payload, array $headers): Result;
}
