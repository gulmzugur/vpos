<?php

declare(strict_types=1);

namespace Vpos\Tests\Statement;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Vpos\Enum\Currency;
use Vpos\Enum\Direction;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Statement\Matcher;
use Vpos\Statement\Transaction;

final class MatcherTest extends TestCase
{
    private const FIRST = 'TR330006100519786457841326';
    private const SECOND = 'TR320010009999901234567890';

    private function pending(
        string $order,
        string $amount,
        string $ref,
        ?DateTimeImmutable $expiry = null,
        string $iban = self::FIRST,
    ): Pending {
        return new Pending(
            provider: 'havale',
            order: $order,
            amount: Money::of($amount, Currency::TRY),
            reference: $ref,
            expires: $expiry,
            context: ['ibans' => $iban],
        );
    }

    private function tx(
        string $key,
        string $amount,
        string $desc,
        Direction $direction = Direction::CREDIT,
        string $iban = self::FIRST,
        Currency $currency = Currency::TRY,
        ?DateTimeImmutable $date = null,
    ): Transaction {
        return new Transaction(
            key: $key,
            iban: $iban,
            direction: $direction,
            amount: Money::of($amount, $currency),
            date: $date ?? new DateTimeImmutable('2026-12-26 12:00:00'),
            description: $desc,
        );
    }

    public function testExactMatchGoesToMatched(): void
    {
        $matcher = new Matcher();
        $p = $this->pending('ORD-1', '149.90', 'VPOS-AB12CD', new DateTimeImmutable('2026-12-29 23:59:59'));
        $t = $this->tx('tx-1', '149.90', 'HAVALE VPOS-AB12CD SIPARIS');

        $report = $matcher->match([$p], [$t]);

        self::assertCount(1, $report->matched);
        self::assertCount(0, $report->review);
        self::assertSame('ORD-1', $report->matched[0]->pending->order);
        self::assertSame('tx-1', $report->matched[0]->transaction->key);
    }

    public function testWrongAmountCurrencyIbanOrExpiredGoesToReview(): void
    {
        $matcher = new Matcher();
        $p = $this->pending('ORD-2', '100.00', 'VPOS-REF2', new DateTimeImmutable('2026-12-25 12:00:00'));

        $report = $matcher->match([$p], [
            $this->tx('tx-short', '99.99', 'VPOS-REF2', date: new DateTimeImmutable('2026-12-25 10:00:00')),
            $this->tx('tx-curr', '100.00', 'VPOS-REF2', currency: Currency::USD, date: new DateTimeImmutable('2026-12-25 10:00:00')),
            $this->tx('tx-iban', '100.00', 'VPOS-REF2', iban: self::SECOND, date: new DateTimeImmutable('2026-12-25 10:00:00')),
            $this->tx('tx-exp', '100.00', 'VPOS-REF2', date: new DateTimeImmutable('2026-12-26 10:00:00')),
        ]);

        self::assertCount(0, $report->matched);
        self::assertCount(4, $report->review);
    }

    public function testDebitAndProcessedKeysAreIgnored(): void
    {
        $matcher = new Matcher();
        $p = $this->pending('ORD-3', '100.00', 'VPOS-REF3');

        $report = $matcher->match([$p], [
            $this->tx('tx-debit', '100.00', 'VPOS-REF3', direction: Direction::DEBIT),
            $this->tx('tx-done', '100.00', 'VPOS-REF3'),
        ], processedKeys: ['tx-done']);

        self::assertCount(0, $report->matched);
        self::assertCount(0, $report->review);
    }

    public function testAmbiguousMultipleTransactionsForSameOrderGoToReview(): void
    {
        $matcher = new Matcher();
        $p = $this->pending('ORD-4', '100.00', 'VPOS-REF4');

        $report = $matcher->match([$p], [
            $this->tx('tx-a', '100.00', 'VPOS-REF4'),
            $this->tx('tx-b', '100.00', 'VPOS-REF4'),
        ]);

        self::assertCount(0, $report->matched);
        self::assertCount(2, $report->review);
    }

    public function testPartialCodeSubstringDoesNotMatch(): void
    {
        $matcher = new Matcher();
        $p = $this->pending('ORD-5', '100.00', 'VPOS-123');

        $report = $matcher->match([$p], [
            $this->tx('tx-sub', '100.00', 'VPOS-1234'),
        ]);

        self::assertCount(0, $report->matched);
        self::assertCount(1, $report->review);
    }
}
