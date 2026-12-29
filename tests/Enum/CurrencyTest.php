<?php

declare(strict_types=1);

namespace Vpos\Tests\Enum;

use PHPUnit\Framework\TestCase;
use Vpos\Enum\Currency;

final class CurrencyTest extends TestCase
{
    public function testIso4217Metadata(): void
    {
        self::assertSame('949', Currency::TRY->numeric());
        self::assertSame(2, Currency::TRY->precision());
        self::assertSame('840', Currency::USD->numeric());
        self::assertSame('978', Currency::EUR->numeric());
        self::assertSame('392', Currency::JPY->numeric());
        self::assertSame(0, Currency::JPY->precision());
        self::assertSame('414', Currency::KWD->numeric());
        self::assertSame(3, Currency::KWD->precision());

        self::assertSame(Currency::TRY, Currency::resolve('949'));
        self::assertSame(Currency::ALL, Currency::resolve('8'));
        self::assertNull(Currency::resolve('000'));
    }
}
