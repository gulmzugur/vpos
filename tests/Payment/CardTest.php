<?php

declare(strict_types=1);

namespace Vpos\Tests\Payment;

use LogicException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Vpos\Enum\Scheme;
use Vpos\Payment\Card;

final class CardTest extends TestCase
{
    public function testCardDetectsTroyAndOtherSchemes(): void
    {
        $troy = new Card('9792 0000 0000 0001', 12, 2029, '123', 'Test Kullanıcı');
        self::assertSame(Scheme::TROY, $troy->scheme());
        self::assertSame('979200', $troy->bin());
        self::assertSame('0001', $troy->last());
        self::assertSame('979200******0001', $troy->masked());
        self::assertSame('12', $troy->mm());
        self::assertSame('29', $troy->yy());

        $visa = new Card('4000000000000002', 5, 28, '123');
        self::assertSame(Scheme::VISA, $visa->scheme());
        self::assertSame(2028, $visa->year);
        self::assertSame('05', $visa->mm());

        $mc = new Card('5500000000000004', 1, 2030, '123');
        self::assertSame(Scheme::MASTERCARD, $mc->scheme());

        $amex = new Card('370000000000002', 1, 2030, '1234');
        self::assertSame(Scheme::AMEX, $amex->scheme());
    }

    #[Group('security')]
    public function testCardDebugInfoMasksPanAndRedactsCvv(): void
    {
        $card = new Card('9792001234567890', 6, 2029, '987', 'Ad Soyad');
        $debug = $card->__debugInfo();

        self::assertSame('979200******7890', $debug['number']);
        self::assertSame('***', $debug['cvv']);
        self::assertStringNotContainsString('9792001234567890', print_r($card, true));
        self::assertStringNotContainsString('987', print_r($card, true));
    }

    #[Group('security')]
    public function testCardCannotBeSerialized(): void
    {
        $card = new Card('9792001234567890', 6, 2029, '987');

        $this->expectException(LogicException::class);
        serialize($card);
    }

    #[Group('security')]
    public function testCardJsonContainsOnlyDisplayData(): void
    {
        $card = new Card('9792001234567890', 6, 2035, '987', 'Demo Holder');
        $json = json_encode(['card' => $card], JSON_THROW_ON_ERROR);

        self::assertSame(
            ['card' => ['number' => '979200******7890', 'scheme' => $card->scheme()->value]],
            json_decode($json, true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertStringNotContainsString('Demo Holder', print_r($card, true));
    }
}
