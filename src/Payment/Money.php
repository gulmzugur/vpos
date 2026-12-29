<?php

declare(strict_types=1);

namespace Vpos\Payment;

use InvalidArgumentException;
use Vpos\Enum\Currency;

/** An amount in integer minor units of one currency. */
final readonly class Money
{
    /**
     * Store a nonnegative amount in minor units.
     *
     * @throws InvalidArgumentException If the amount is negative.
     */
    public function __construct(
        public int $amount,
        public Currency $currency,
    ) {
        if ($amount < 0) {
            throw new InvalidArgumentException('Tutar negatif olamaz.');
        }
    }

    /** Create an amount from integer minor units. */
    public static function minor(int $minorUnits, Currency $currency): self
    {
        return new self($minorUnits, $currency);
    }

    /**
     * Parse major units without floating-point arithmetic.
     *
     * @throws InvalidArgumentException If the value or precision is invalid.
     */
    public static function of(string|int $amount, Currency $currency): self
    {
        $raw = trim((string) $amount);

        if ($raw === '' || !preg_match('/^\d+(?:\.\d+)?$/', $raw)) {
            throw new InvalidArgumentException(sprintf('Geçersiz tutar biçimi: "%s".', $raw));
        }

        $precision = $currency->precision();
        $parts = explode('.', $raw, 2);
        $whole = $parts[0];
        $fraction = $parts[1] ?? '';

        if ($precision === 0) {
            if ($fraction !== '' && ltrim($fraction, '0') !== '') {
                throw new InvalidArgumentException(
                    sprintf('%s para birimi ondalık alt birim kabul etmez: "%s".', $currency->value, $raw),
                );
            }

            $minor = self::parse($whole, $raw);

            return new self($minor, $currency);
        }

        if (strlen($fraction) > $precision) {
            throw new InvalidArgumentException(
                sprintf(
                    '%s para birimi en fazla %d ondalık basamak kabul eder: "%s".',
                    $currency->value,
                    $precision,
                    $raw,
                ),
            );
        }

        $decimals = str_pad($fraction, $precision, '0', STR_PAD_RIGHT);
        $combined = ltrim($whole . $decimals, '0');
        $minor = $combined === '' ? 0 : self::parse($combined, $raw);

        return new self($minor, $currency);
    }

    /** Format major units with the currency's fractional precision. */
    public function format(): string
    {
        $precision = $this->currency->precision();

        if ($precision === 0) {
            return (string) $this->amount;
        }

        $digits = str_pad((string) $this->amount, $precision + 1, '0', STR_PAD_LEFT);
        $split = strlen($digits) - $precision;

        return substr($digits, 0, $split) . '.' . substr($digits, $split);
    }

    /** Compare both the amount and the currency. */
    public function equals(self $other): bool
    {
        return $this->amount === $other->amount && $this->currency === $other->currency;
    }

    /** Check whether the amount exceeds zero. */
    public function positive(): bool
    {
        return $this->amount > 0;
    }

    /** Check whether the amount is zero. */
    public function zero(): bool
    {
        return $this->amount === 0;
    }

    /**
     * Convert digits to an integer while checking for overflow.
     *
     * @throws InvalidArgumentException If the amount exceeds the integer range.
     */
    private static function parse(string $digits, string $original): int
    {
        $max = (string) PHP_INT_MAX;

        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && $digits > $max)) {
            throw new InvalidArgumentException(sprintf('Tutar tam sayı sınırını aşıyor: "%s".', $original));
        }

        return (int) $digits;
    }
}
