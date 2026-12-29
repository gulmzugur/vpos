<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Akbank;

use Vpos\Driver\Akbank\Signer;
use Vpos\Enum\Code;
use Vpos\Enum\Currency;
use Vpos\Enum\Status;
use Vpos\Failure\Transport as Network;
use Vpos\Http;
use Vpos\Payment\Card;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;
use Vpos\Tests\Contract\DriverCase;
use Vpos\Tests\Support\Transport;
use Vpos\Vpos;

final class DriverTest extends DriverCase
{
    private const PAN = '9792000000000001';
    private const CVV = '741';
    private const SECRET = 'AKBANK_SECRET_KEY_123';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('akbank', [
            'merchant' => ['safe' => ['id' => 'MERCH-SAFE-1']],
            'terminal' => ['safe' => ['id' => 'TERM-SAFE-1']],
            'secret' => ['key' => self::SECRET],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-AK-1', bool $secure = true, bool $capture = true): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            installments: 3,
            redirect: 'https://site.test/odeme/donus',
            secure: $secure,
            capture: $capture,
            ip: '127.0.0.1',
        );
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        $data = array_merge([
            'orderId' => $pending->order,
            'amount' => $pending->amount->format(),
            'currencyCode' => $pending->amount->currency->numeric(),
            'mdStatus' => '1',
            'secureId' => 'SEC-ID-1',
            'secureEcomInd' => '05',
            'secureData' => 'SEC-DATA-1',
            'secureMd' => 'SEC-MD-1',
            'hashParams' => 'orderId+amount+currencyCode+mdStatus+secureId+secureEcomInd+secureData+secureMd',
        ], $overrides);

        $concat = $data['orderId']
            . $data['amount']
            . $data['currencyCode']
            . $data['mdStatus']
            . $data['secureId']
            . $data['secureEcomInd']
            . $data['secureData']
            . $data['secureMd'];

        $data['hash'] = Signer::hashBody($concat, self::SECRET);

        return $data;
    }

    protected function approval(): Result
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'responseCode' => 'VPS-0000',
            'responseMessage' => 'Approved',
            'transaction' => ['authCode' => 'AK1234', 'rrn' => '636011223344'],
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('636011223344', $result->reference);
        self::assertSame('AK1234', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'responseCode' => 'VPS-0051',
            'hostResponseCode' => '51',
            'hostMessage' => 'Yetersiz bakiye',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DEC'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame(Code::FUNDS, $result->error?->code);

        return $result;
    }

    protected function rejection(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3D'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, ['mdStatus' => '0']));
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function forgery(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SIG'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);
        $cb['hash'] = 'sahte-akbank-hash';

        $result = $vpos->complete($init->pending, $cb);
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function tampering(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-AMT'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending, ['amount' => '1.00']);

        $result = $vpos->complete($init->pending, $cb);
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function duplicate(): array
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'responseCode' => 'VPS-0000',
            'transaction' => ['authCode' => 'AK1', 'rrn' => 'RRN1'],
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'responseCode' => 'VPS-2001',
            'hostResponseCode' => '05',
            'responseMessage' => 'Duplicate orderId',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DUP'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);

        return [$vpos->complete($init->pending, $cb), $vpos->complete($init->pending, $cb)];
    }

    protected function timeout(): Result
    {
        $this->transport->fail(new Network('Timed out', timeout: true, sent: true));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TO'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function unmapped(): Result
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'responseCode' => 'VPS-9999',
            'hostResponseCode' => '88',
            'responseMessage' => 'Bilinmeyen hata',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNM'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function secrets(): array
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SEC'));
        self::assertNotNull($init->pending);

        return [
            'pending' => $init->pending->array(),
            'pan' => self::PAN,
            'cvv' => self::CVV,
        ];
    }

    public function testManagementOperations(): void
    {
        $ok = json_encode(['responseCode' => 'VPS-0000', 'transaction' => ['rrn' => 'R1', 'authCode' => 'A1']], JSON_THROW_ON_ERROR);
        $query = json_encode(['responseCode' => 'VPS-0000', 'txnDetailList' => [['txnStatus' => 'S', 'rrn' => 'R1']]], JSON_THROW_ON_ERROR);

        $this->transport
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $query))
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok));

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('S-M1', secure: false, capture: false))->authorized());
        self::assertSame(Status::PAID, $vpos->query('S-M1')->status);
        self::assertTrue($vpos->capture('S-M1', Money::of('149.90', Currency::TRY))->paid());
        self::assertSame(Status::REFUNDED, $vpos->refund('S-M1', Money::of('50.00', Currency::TRY))->status);
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-M1')->status);
    }
}
