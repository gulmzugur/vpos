<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\PayFor;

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
use Vpos\Support\Sign;
use Vpos\Tests\Contract\DriverCase;
use Vpos\Tests\Support\Transport;
use Vpos\Vpos;

final class DriverTest extends DriverCase
{
    private const PAN = '9792000000000001';
    private const CVV = '741';
    private const MERCHANT = '085300000009704';
    private const USER = 'QNB_API_KULLANICI_3DPAY';
    private const KEY = '12345678';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('qnb', [
            'merchant' => ['id' => self::MERCHANT],
            'user' => ['code' => self::USER, 'password' => 'UcBN0'],
            'store' => ['key' => self::KEY],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-PF-1', bool $secure = true, bool $capture = true): Request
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
            'OrderId' => $pending->order,
            'PurchAmount' => $pending->amount->format(),
            'Currency' => $pending->amount->currency->numeric(),
            'AuthCode' => '',
            'ProcReturnCode' => '00',
            '3DStatus' => '1',
            'ResponseRnd' => 'RND-RESP-1',
            'RequestGuid' => 'GUID-123',
        ], $overrides);

        $data['ResponseHash'] = Sign::sha1Base64(
            self::MERCHANT
            . self::KEY
            . $data['OrderId']
            . $data['AuthCode']
            . $data['ProcReturnCode']
            . $data['3DStatus']
            . $data['ResponseRnd']
            . self::USER,
        );

        return $data;
    }

    protected function approval(): Result
    {
        $this->transport->reply(new Http\Response(200, <<<'XML'
<PayforResponse>
    <ProcReturnCode>00</ProcReturnCode>
    <HostRefNum>QNB-REF-1</HostRefNum>
    <AuthCode>QNB001</AuthCode>
</PayforResponse>
XML));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('QNB-REF-1', $result->reference);

        return $result;
    }

    protected function decline(): Result
    {
        $this->transport->reply(new Http\Response(200, <<<'XML'
<PayforResponse>
    <ProcReturnCode>51</ProcReturnCode>
    <ErrMsg>Yetersiz bakiye</ErrMsg>
</PayforResponse>
XML));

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

        $result = $vpos->complete($init->pending, $this->notification($init->pending, ['3DStatus' => '0']));
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function forgery(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SIG'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);
        $cb['ResponseHash'] = 'SAHTE_HASH';

        $result = $vpos->complete($init->pending, $cb);
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function tampering(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-AMT'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending, ['PurchAmount' => '1.00']);

        $result = $vpos->complete($init->pending, $cb);
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function duplicate(): array
    {
        $this->transport->reply(new Http\Response(200, '<PayforResponse><ProcReturnCode>00</ProcReturnCode><HostRefNum>R1</HostRefNum></PayforResponse>'));
        $this->transport->reply(new Http\Response(200, '<PayforResponse><ProcReturnCode>05</ProcReturnCode><ErrMsg>Duplicate</ErrMsg></PayforResponse>'));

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
        $this->transport->reply(new Http\Response(200, '<PayforResponse><ProcReturnCode>88</ProcReturnCode><ErrMsg>Özel hata</ErrMsg></PayforResponse>'));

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
        $ok = '<PayforResponse><ProcReturnCode>00</ProcReturnCode><HostRefNum>R1</HostRefNum><AuthCode>A1</AuthCode></PayforResponse>';
        $query = '<PayforResponse><ProcReturnCode>00</ProcReturnCode><TxnStatus>S</TxnStatus><HostRefNum>R1</HostRefNum></PayforResponse>';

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
