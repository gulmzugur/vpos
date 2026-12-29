<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\PosNetV1;

use Vpos\Driver\PosNetV1\Signer;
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
    private const SECRET = 'ALBARAKA_SECRET_123';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('albaraka', [
            'merchant' => ['id' => '6700000001'],
            'terminal' => ['id' => '67000001'],
            'posnet' => ['id' => '12345'],
            'secret' => ['key' => self::SECRET],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-ALB-1', bool $secure = true, bool $capture = true): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            installments: 3,
            redirect: 'https://site.test/odeme/donus',
            secure: $secure,
            capture: $capture,
        );
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        $data = array_merge([
            'MerchantNo' => '6700000001',
            'TerminalNo' => '67000001',
            'OrderId' => $pending->order,
            'Amount' => (string) $pending->amount->amount,
            'CurrencyCode' => 'TL',
            'MdStatus' => '1',
            'SecureTransactionId' => 'STX-1',
            'CAVV' => 'CAVV-1',
            'ECI' => '05',
            'MD' => 'MD-1',
            'MacParams' => 'MerchantNo:TerminalNo:OrderId:Amount:MdStatus',
        ], $overrides);

        $data['Mac'] = Signer::hash([
            $data['MerchantNo'],
            $data['TerminalNo'],
            $data['OrderId'],
            $data['Amount'],
            $data['MdStatus'],
        ], self::SECRET);

        return $data;
    }

    protected function approval(): Result
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'ServiceResponseData' => ['ResponseCode' => '0000', 'ResponseDescription' => 'Onaylandı'],
            'ReferenceCode' => 'ALB-REF-1',
            'AuthCode' => 'ALB001',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('ALB-REF-1', $result->reference);

        return $result;
    }

    protected function decline(): Result
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'ServiceResponseData' => ['ResponseCode' => '0051', 'ResponseDescription' => 'Yetersiz bakiye'],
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

        $result = $vpos->complete($init->pending, $this->notification($init->pending, ['MdStatus' => '0']));
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function forgery(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SIG'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);
        $cb['Mac'] = 'SAHTE_MAC';

        $result = $vpos->complete($init->pending, $cb);
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function tampering(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-AMT'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending, ['Amount' => '100']);

        $result = $vpos->complete($init->pending, $cb);
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function duplicate(): array
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'ServiceResponseData' => ['ResponseCode' => '0000'],
            'ReferenceCode' => 'REF-D',
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'ServiceResponseData' => ['ResponseCode' => '0005', 'ResponseDescription' => 'Duplicate'],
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
            'ServiceResponseData' => ['ResponseCode' => '9876', 'ResponseDescription' => 'Özel hata'],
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
        $ok = json_encode(['ServiceResponseData' => ['ResponseCode' => '0000'], 'ReferenceCode' => 'R1', 'AuthCode' => 'A1'], JSON_THROW_ON_ERROR);

        $this->transport
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok));

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('S-M1', secure: false, capture: false))->authorized());
        self::assertTrue($vpos->capture('S-M1', Money::of('149.90', Currency::TRY), reference: 'R1')->paid());
        self::assertSame(Status::REFUNDED, $vpos->refund('S-M1', Money::of('50.00', Currency::TRY), reference: 'R1')->status);
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-M1', reference: 'R1')->status);
    }

    public function testQuery(): void
    {
        $this->transport
            ->reply(new Http\Response(200, json_encode([
                'ServiceResponseData' => ['ResponseCode' => '0000'],
                'TransactionData' => [
                    ['TransactionStatus' => '1', 'TransactionType' => 'Sale', 'ReferenceCode' => 'REF-Q1', 'AuthCode' => 'AUTH1'],
                ],
            ], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode([
                'ServiceResponseData' => ['ResponseCode' => '0000'],
                'TransactionData' => [
                    ['TransactionStatus' => '1', 'TransactionType' => 'Reverse', 'ReferenceCode' => 'REF-Q2'],
                ],
            ], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode([
                'ServiceResponseData' => ['ResponseCode' => '0000'],
                'TransactionData' => [],
            ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $paid = $vpos->query('S-Q1');
        self::assertSame(Status::PAID, $paid->status);
        self::assertSame('REF-Q1', $paid->reference);
        self::assertSame(Status::CANCELLED, $vpos->query('S-Q2')->status);
        self::assertSame(Status::PENDING, $vpos->query('S-Q3')->status);
    }
}
