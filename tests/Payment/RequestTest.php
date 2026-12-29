<?php

declare(strict_types=1);

namespace Vpos\Tests\Payment;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Vpos\Enum\Currency;
use Vpos\Payment\Money;
use Vpos\Payment\Request;

final class RequestTest extends TestCase
{
    public function testValidation(): void
    {
        $valid = new Request('S-1', Money::of('10.00', Currency::TRY), installments: 3);
        self::assertSame('S-1', $valid->order);
        self::assertSame(3, $valid->installments);

        $this->expectException(InvalidArgumentException::class);
        new Request('   ', Money::of('10.00', Currency::TRY));
    }

    public function testRejectsZeroAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request('S-1', Money::of('0.00', Currency::TRY));
    }

    public function testRejectsInvalidInstallments(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request('S-1', Money::of('10.00', Currency::TRY), installments: 0);
    }
}
