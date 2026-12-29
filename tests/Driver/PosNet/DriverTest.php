<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\PosNet;

use Vpos\Driver\PosNet\Signer;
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
    private const MERCHANT = '6706598320';
    private const TERMINAL = '67322946';
    private const KEY = '10,10,10,10,10,10,10,10';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('yapikredi', [
            'merchant' => ['id' => self::MERCHANT],
            'terminal' => ['id' => self::TERMINAL],
            'posnet' => ['id' => '27426'],
            'encryption' => ['key' => self::KEY],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-PN-1', bool $secure = true, bool $capture = true): Request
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

    private function initialize(): void
    {
        $this->transport->reply(new Http\Response(200, <<<'XML'
<posnetResponse>
    <approved>1</approved>
    <oosRequestDataResponse>
        <data1>DATA1_TOKEN</data1>
        <data2>DATA2_TOKEN</data2>
        <sign>SIGN_TOKEN</sign>
    </oosRequestDataResponse>
</posnetResponse>
XML));
    }

    private function resolve(
        Pending $pending,
        string $authentication = '1',
        ?string $total = null,
        ?string $signature = null,
    ): void {
        $xid = (string) ($pending->context['xid'] ?? '');
        $amount = $total ?? (string) $pending->amount->amount;
        $currency = 'TL';

        $digest = Signer::firstHash(self::KEY, self::TERMINAL);
        $mac = $signature ?? base64_encode(hash('sha256', implode(';', [
            $authentication,
            $xid,
            $amount,
            $currency,
            self::MERCHANT,
            $digest,
        ]), true));

        $xml = sprintf(
            '<posnetResponse><approved>1</approved><oosResolveMerchantDataResponse><xid>%s</xid><amount>%s</amount><currency>%s</currency><mdStatus>%s</mdStatus><mac>%s</mac></oosResolveMerchantDataResponse></posnetResponse>',
            $xid,
            $amount,
            $currency,
            $authentication,
            $mac,
        );

        $this->transport->reply(new Http\Response(200, $xml));
    }

    /**
     * @return array<string, string>
     */
    private function notification(): array
    {
        return [
            'BankPacket' => 'BANK_PKT',
            'MerchantPacket' => 'MERCH_PKT',
            'Sign' => 'SIGN_PKT',
        ];
    }

    protected function approval(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('SOK1'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $this->resolve($init->pending);
        $this->transport->reply(new Http\Response(200, <<<'XML'
<posnetResponse>
    <approved>1</approved>
    <hostlogkey>HLK-001</hostlogkey>
    <authCode>PN1234</authCode>
</posnetResponse>
XML));

        $result = $vpos->complete($init->pending, $this->notification());
        self::assertSame('HLK-001', $result->reference);
        self::assertSame('PN1234', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('SDEC1'));
        self::assertNotNull($init->pending);

        $this->resolve($init->pending);
        $this->transport->reply(new Http\Response(200, <<<'XML'
<posnetResponse>
    <approved>0</approved>
    <respCode>0051</respCode>
    <respText>Yetersiz limit</respText>
</posnetResponse>
XML));

        $result = $vpos->complete($init->pending, $this->notification());
        self::assertSame(Code::FUNDS, $result->error?->code);

        return $result;
    }

    protected function rejection(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S3D1'));
        self::assertNotNull($init->pending);

        $this->resolve($init->pending, authentication: '0');

        $result = $vpos->complete($init->pending, $this->notification());
        // Yalnızca init + resolve yapılmalı, oosTranData gönderilmemeli
        self::assertSame(2, $this->transport->count());

        return $result;
    }

    protected function forgery(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('SSIG1'));
        self::assertNotNull($init->pending);

        $this->resolve($init->pending, signature: 'SAHTE_MAC');

        $result = $vpos->complete($init->pending, $this->notification());
        self::assertSame(2, $this->transport->count());

        return $result;
    }

    protected function tampering(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('SAMT1'));
        self::assertNotNull($init->pending);

        $this->resolve($init->pending, total: '100');

        $result = $vpos->complete($init->pending, $this->notification());
        self::assertSame(2, $this->transport->count());

        return $result;
    }

    protected function duplicate(): array
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('SDUP1'));
        self::assertNotNull($init->pending);

        $this->resolve($init->pending);
        $this->transport->reply(new Http\Response(200, '<posnetResponse><approved>1</approved><hostlogkey>HLK-D</hostlogkey></posnetResponse>'));
        $this->resolve($init->pending);
        $this->transport->reply(new Http\Response(200, '<posnetResponse><approved>0</approved><respCode>0005</respCode><respText>Duplicate</respText></posnetResponse>'));

        $cb = $this->notification();

        return [$vpos->complete($init->pending, $cb), $vpos->complete($init->pending, $cb)];
    }

    protected function timeout(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('STO1'));
        self::assertNotNull($init->pending);

        $this->resolve($init->pending);
        $this->transport->fail(new Network('Timed out', timeout: true, sent: true));

        $result = $vpos->complete($init->pending, $this->notification());
        self::assertSame(3, $this->transport->count());

        return $result;
    }

    protected function unmapped(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('SUNM1'));
        self::assertNotNull($init->pending);

        $this->resolve($init->pending);
        $this->transport->reply(new Http\Response(200, '<posnetResponse><approved>0</approved><respCode>0999</respCode><respText>Özel hata</respText></posnetResponse>'));

        return $vpos->complete($init->pending, $this->notification());
    }

    protected function secrets(): array
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('SSEC1'));
        self::assertNotNull($init->pending);

        return [
            'pending' => $init->pending->array(),
            'pan' => self::PAN,
            'cvv' => self::CVV,
        ];
    }

    public function testManagementOperations(): void
    {
        $ok = '<posnetResponse><approved>1</approved><hostlogkey>HLK-M1</hostlogkey><authCode>A1</authCode></posnetResponse>';
        $query = '<posnetResponse><approved>1</approved><transactions><transaction><state>Sale</state><hostLogKey>HLK-M1</hostLogKey></transaction></transactions></posnetResponse>';

        $this->transport
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $query))
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok));

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('SM1', secure: false, capture: false))->authorized());
        self::assertSame(Status::PAID, $vpos->query('SM1')->status);
        self::assertTrue($vpos->capture('SM1', Money::of('149.90', Currency::TRY), reference: 'HLK-M1')->paid());
        self::assertSame(Status::REFUNDED, $vpos->refund('SM1', Money::of('50.00', Currency::TRY), reference: 'HLK-M1')->status);
        self::assertSame(Status::CANCELLED, $vpos->cancel('SM1', reference: 'HLK-M1')->status);
    }
}
