<?php

declare(strict_types=1);

namespace Vpos\Tests\Payment;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Vpos\Enum\Currency;
use Vpos\Payment\Money;

final class MoneyTest extends TestCase
{
    public function testMoneyOfParsesWithoutFloat(): void
    {
        $try = Money::of('149.90', Currency::TRY);
        self::assertSame(14990, $try->amount);
        self::assertSame('149.90', $try->format());

        $decimal = Money::of('10.5', Currency::TRY);
        self::assertSame(1050, $decimal->amount);
        self::assertSame('10.50', $decimal->format());

        $jpy = Money::of('1500', Currency::JPY);
        self::assertSame(1500, $jpy->amount);
        self::assertSame('1500', $jpy->format());

        $kwd = Money::of('12.345', Currency::KWD);
        self::assertSame(12345, $kwd->amount);
        self::assertSame('12.345', $kwd->format());

        $small = Money::minor(5, Currency::TRY);
        self::assertSame('0.05', $small->format());
    }

    public function testMoneyRejectsNegativeOrInvalidScale(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::minor(-1, Currency::TRY);
    }

    public function testMoneyRejectsTooManyDecimals(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::of('10.999', Currency::TRY);
    }

    public function testMoneyRejectsDecimalsForZeroMinorUnitCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::of('100.5', Currency::JPY);
    }

    public function testMoneyEquality(): void
    {
        self::assertTrue(Money::of('10.00', Currency::TRY)->equals(Money::minor(1000, Currency::TRY)));
        self::assertFalse(Money::of('10.00', Currency::TRY)->equals(Money::of('10.00', Currency::USD)));
    }
}
