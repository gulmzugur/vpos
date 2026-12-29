<?php

declare(strict_types=1);

namespace Vpos\Driver\Paynkolay;

use Vpos\Support\Sign;

/** Handles Paynkolay request and callback signatures. */
final class Signer
{
    /**
     * Compute the provider's request hash.
     *
     * @param list<string> $parts
     */
    public static function hash(array $parts): string
    {
        return Sign::sha512Base64(implode('|', $parts));
    }

    /**
     * Validate the completed payment against its pending state.
     *
     * @param list<string> $parts
     */
    public static function verify(string $received, array $parts): bool
    {
        if ($received === '') {
            return false;
        }

        return Sign::equals(self::hash($parts), $received);
    }
}
