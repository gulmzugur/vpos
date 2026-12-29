<?php

declare(strict_types=1);

namespace Vpos\Tests\Statement;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Vpos\Enum\Currency;
use Vpos\Enum\Direction;
use Vpos\Failure\Config;
use Vpos\Failure\Failure;
use Vpos\Http;
use Vpos\Payment\Account;
use Vpos\Statement\Garanti;
use Vpos\Tests\Support\Transport;

final class GarantiTest extends TestCase
{
    private const IBAN = 'TR330006100519786457841326';

    private function account(): Account
    {
        return new Account('g1', 'Garanti BBVA', 'Firma A.Ş.', self::IBAN, Currency::TRY);
    }

    private function provider(Transport $transport, int $limit = 2): Garanti
    {
        return new Garanti(
            clientId: 'cli-1',
            clientSecret: 'sec-1',
            consentId: 'cons-1',
            unitNum: '100',
            accountNum: '6299999',
            transport: $transport,
            pageSize: $limit,
        );
    }

    private function token(Transport $transport, string $token): void
    {
        $transport->reply(new Http\Response(200, json_encode(['access_token' => $token], JSON_THROW_ON_ERROR)));
    }

    public function testFetchesSingleUseTokenPerPageAndChunksOver30Days(): void
    {
        $transport = new Transport();

        // Chunk 1 (30 days), page 1 (2 items == pageSize -> fetches page 2)
        $this->token($transport, 'TOK-1');
        $transport->reply(new Http\Response(200, json_encode([
            'transactions' => [
                [
                    'txnCreditDebitIndicator' => 'A',
                    'amount' => '149.90',
                    'currencyCode' => 'TL ',
                    'activityDate' => '2026-11-05T10:15:00',
                    'explanation' => 'HAVALE VPOS-AA11BB',
                    'transactionId' => 'EFT',
                    'transactionReferenceId' => 'REF-1',
                    'transactionInstanceId' => 'INST-1',
                    'enrichmentInformation' => ['counterpartyName' => 'Ali Veli'],
                ],
                [
                    'txnCreditDebitIndicator' => 'B',
                    'amount' => '25.00',
                    'currencyCode' => 'TL',
                    'activityDate' => '2026-11-06T11:00:00',
                    'explanation' => 'MASRAF',
                    'transactionId' => 'FEE',
                    'transactionReferenceId' => 'REF-2',
                    'transactionInstanceId' => 'INST-2',
                ],
            ],
        ], JSON_THROW_ON_ERROR)));

        // Chunk 1, page 2 (1 item < pageSize -> stop chunk 1)
        $this->token($transport, 'TOK-2');
        $transport->reply(new Http\Response(200, json_encode([
            'transactions' => [
                [
                    'txnCreditDebitIndicator' => 'A',
                    'amount' => '50.00',
                    'currencyCode' => 'TL',
                    'activityDate' => '2026-11-10',
                    'explanation' => 'HAVALE 3',
                    'transactionId' => 'EFT',
                    'balance' => '1050.00',
                ],
            ],
        ], JSON_THROW_ON_ERROR)));

        // Chunk 2 (remaining 5 days), page 1 (0 items)
        $this->token($transport, 'TOK-3');
        $transport->reply(new Http\Response(200, json_encode(['transactions' => []], JSON_THROW_ON_ERROR)));

        $provider = $this->provider($transport, limit: 2);
        $transactions = $provider->transactions(
            $this->account(),
            new DateTimeImmutable('2026-11-01 00:00:00'),
            new DateTimeImmutable('2026-12-06 00:00:00'),
        );

        // 3 token calls + 3 gettransactions calls = 6 requests total
        self::assertSame(6, $transport->count());
        self::assertCount(3, $transactions);
        self::assertSame(Direction::CREDIT, $transactions[0]->direction);
        self::assertSame(14990, $transactions[0]->amount->amount);
        self::assertSame(Currency::TRY, $transactions[0]->amount->currency);
        self::assertSame('Ali Veli', $transactions[0]->sender);
        self::assertSame(Direction::DEBIT, $transactions[1]->direction);
        self::assertNotSame($transactions[0]->key, $transactions[2]->key);
    }

    public function testReasonCodeErrorThrowsVposException(): void
    {
        $transport = new Transport();
        $this->token($transport, 'TOK-ERR');
        $transport->reply(new Http\Response(200, json_encode(['reasonCode' => 4], JSON_THROW_ON_ERROR)));

        $this->expectException(Failure::class);
        $this->expectExceptionMessage('consentId');

        $this->provider($transport)->transactions(
            $this->account(),
            new DateTimeImmutable('2026-12-01'),
            new DateTimeImmutable('2026-12-05'),
        );
    }

    public function testUnauthorizedTokenThrowsConfigurationException(): void
    {
        $transport = new Transport();
        $transport->reply(new Http\Response(401, '{"error":"invalid_client"}'));

        $this->expectException(Config::class);

        $this->provider($transport)->transactions(
            $this->account(),
            new DateTimeImmutable('2026-12-01'),
            new DateTimeImmutable('2026-12-05'),
        );
    }
}
