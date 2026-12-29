<?php

declare(strict_types=1);

namespace Vpos\Tests\Payment;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Vpos\Enum\Currency;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;

final class PendingTest extends TestCase
{
    public function testRoundTripSerialization(): void
    {
        $expires = new DateTimeImmutable('2026-12-31T23:59:59+00:00');
        $pending = new Pending(
            provider: 'garanti',
            order: 'S-100',
            amount: Money::of('249.90', Currency::TRY),
            capture: false,
            reference: 'REF-100',
            expires: $expires,
            context: ['step' => '3d', 'attempt' => 1, 'flag' => true, 'empty' => null],
        );

        $restored = Pending::from($pending->array());

        self::assertSame('garanti', $restored->provider);
        self::assertSame('S-100', $restored->order);
        self::assertSame(24990, $restored->amount->amount);
        self::assertSame(Currency::TRY, $restored->amount->currency);
        self::assertFalse($restored->capture);
        self::assertSame('REF-100', $restored->reference);
        self::assertSame($expires->getTimestamp(), $restored->expires?->getTimestamp());
        self::assertSame(['step' => '3d', 'attempt' => 1, 'flag' => true, 'empty' => null], $restored->context);
    }

    public function testRejectsEmptyProvider(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Pending('', 'S-1', Money::of('10.00', Currency::TRY));
    }

    public function testRejectsEmptyOrder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Pending('garanti', '', Money::of('10.00', Currency::TRY));
    }

    public function testRejectsInvalidSerializedPayload(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pending::from(['provider' => 'garanti']);
    }
}
