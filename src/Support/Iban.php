<?php

declare(strict_types=1);

namespace Vpos\Support;

/** Normalizes IBANs and verifies their check digits. */
final class Iban
{
    /** Remove whitespace and uppercase the IBAN. */
    public static function normalize(string $iban): string
    {
        $cleaned = preg_replace('/\s+/', '', $iban) ?? '';

        return strtoupper($cleaned);
    }

    /** Check the IBAN structure and modulo 97 checksum. */
    public static function valid(string $iban): bool
    {
        $normalized = self::normalize($iban);

        if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $normalized)) {
            return false;
        }

        if (str_starts_with($normalized, 'TR') && strlen($normalized) !== 26) {
            return false;
        }

        $rearranged = substr($normalized, 4) . substr($normalized, 0, 4);
        $numeric = '';

        $length = strlen($rearranged);
        for ($i = 0; $i < $length; $i++) {
            $char = $rearranged[$i];
            if (ctype_alpha($char)) {
                $numeric .= (string) (ord($char) - 55);
            } else {
                $numeric .= $char;
            }
        }

        return self::mod97($numeric) === 1;
    }

    /** Compute the remainder without overflowing an integer. */
    private static function mod97(string $digits): int
    {
        $remainder = 0;
        $length = strlen($digits);

        for ($i = 0; $i < $length; $i++) {
            $remainder = ($remainder * 10 + (int) $digits[$i]) % 97;
        }

        return $remainder;
    }

    /**
     * @deprecated valid()
     */
    public static function isValid(string $iban): bool
    {
        return self::valid($iban);
    }
}
