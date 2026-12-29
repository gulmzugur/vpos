<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Garanti;

use Vpos\Driver\Garanti\Signer;
use Vpos\Enum\Code;
use Vpos\Enum\Currency;
use Vpos\Enum\Status;
use Vpos\Failure\Config;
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
    private const KEY = 'GARANTI_STORE_KEY_123';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('garanti', [
            'merchant' => ['id' => '7000679'],
            'terminal' => ['id' => '30691297'],
            'password' => '123qweASD/',
            'refund' => ['password' => '123qweASD/'],
            'store' => ['key' => self::KEY],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-GR-1', bool $secure = true, bool $capture = true): Request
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
            'clientid' => '30691297',
            'orderid' => $pending->order,
            'txnamount' => (string) $pending->amount->amount,
            'txncurrencycode' => $pending->amount->currency->numeric(),
            'mdstatus' => '1',
            'md' => 'GR-MD-123',
            'xid' => 'GR-XID-123',
            'eci' => '05',
            'cavv' => 'GR-CAVV-123',
            'customeripaddress' => '127.0.0.1',
            'hashparams' => 'clientid:orderid:txnamount:txncurrencycode:mdstatus:cavv:eci:md:',
        ], $overrides);

        $concat = $data['clientid']
            . $data['orderid']
            . $data['txnamount']
            . $data['txncurrencycode']
            . $data['mdstatus']
            . $data['cavv']
            . $data['eci']
            . $data['md']
            . self::KEY;

        $data['hash'] = strtoupper(hash('sha512', $concat));

        return $data;
    }

    public function testLegacy(): void
    {
        $request = $this->payment();
        $legacy = Vpos::make('garanti', [
            'merchantId' => '7000679',
            'terminalId' => '30691297',
            'password' => '123qweASD/',
            'storeKey' => self::KEY,
        ], sandbox: true, transport: $this->transport);

        $current = $this->gateway()->pay($request);
        self::assertNotNull($current->action);
        self::assertSame('7000679', $current->action->fields['terminalmerchantid']);
        self::assertSame('14990', $current->action->fields['txnamount']);
        self::assertSame($current->action->fields, $legacy->pay($request)->action?->fields);
        self::assertNotNull($current->pending);
        self::assertSame('3D', $current->pending->context['model']);

        $data = $current->pending->array();
        $data['context'] = ['storeType' => '3D_PAY'];
        $pending = Pending::from($data);
        $callback = $this->notification($pending, ['procreturncode' => '00']);
        self::assertTrue($legacy->complete($pending, $callback)->paid());
        self::assertSame(0, $this->transport->count());
    }

    public function testMissing(): void
    {
        $this->expectException(Config::class);
        Vpos::make('garanti', [
            'merchant' => ['id' => '7000679'],
            'terminal' => ['id' => '30691297'],
            'password' => 'test',
            'store' => ['key' => ''],
            'storeKey' => self::KEY,
        ], sandbox: true, transport: $this->transport);
    }

    protected function approval(): Result
    {
        $this->transport->reply(new Http\Response(200, <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<GVPSResponse>
    <Order><OrderID>S-OK</OrderID></Order>
    <Transaction>
        <Response>
            <Code>00</Code>
            <ReasonCode>00</ReasonCode>
            <Message>Approved</Message>
        </Response>
        <RetrefNum>636012345678</RetrefNum>
        <AuthCode>654321</AuthCode>
    </Transaction>
</GVPSResponse>
XML));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('636012345678', $result->reference);
        self::assertSame('654321', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->transport->reply(new Http\Response(200, <<<'XML'
<GVPSResponse>
    <Transaction>
        <Response>
            <Code>92</Code>
            <ReasonCode>51</ReasonCode>
            <Message>Declined</Message>
            <ErrorMsg>Yetersiz limit</ErrorMsg>
        </Response>
    </Transaction>
</GVPSResponse>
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

        $result = $vpos->complete($init->pending, $this->notification($init->pending, [
            'mdstatus' => '0',
            'mderrormessage' => '3D doğrulaması başarısız',
        ]));

        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function forgery(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SIG'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);
        $cb['hash'] = 'SAHTE_IMZA';

        $result = $vpos->complete($init->pending, $cb);
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function tampering(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-AMT'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending, ['txnamount' => '100']);

        $result = $vpos->complete($init->pending, $cb);
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function duplicate(): array
    {
        $this->transport->reply(new Http\Response(200, <<<'XML'
<GVPSResponse>
    <Transaction>
        <Response><Code>00</Code><ReasonCode>00</ReasonCode><Message>Approved</Message></Response>
        <RetrefNum>RRN-DUP-1</RetrefNum>
    </Transaction>
</GVPSResponse>
XML));
        $this->transport->reply(new Http\Response(200, <<<'XML'
<GVPSResponse>
    <Transaction>
        <Response><Code>92</Code><ReasonCode>05</ReasonCode><ErrorMsg>Aynı sipariş numarası ile işlem mevcut</ErrorMsg></Response>
    </Transaction>
</GVPSResponse>
XML));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DUP'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);
        $first = $vpos->complete($init->pending, $cb);
        $second = $vpos->complete($init->pending, $cb);

        return [$first, $second];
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
        $this->transport->reply(new Http\Response(200, <<<'XML'
<GVPSResponse>
    <Transaction>
        <Response><Code>92</Code><ReasonCode>9988</ReasonCode><ErrorMsg>Özel hata</ErrorMsg></Response>
    </Transaction>
</GVPSResponse>
XML));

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

    public function testV512SignerFixture(): void
    {
        $sec = Signer::securityData('123qweASD/', '30691297');
        self::assertSame(strtoupper(sha1('123qweASD/030691297')), $sec);

        $signature = Signer::hashApi('S-1', '30691297', '', '14990', '949', '123qweASD/');
        self::assertSame(strtoupper(hash('sha512', 'S-13069129714990949' . $sec)), $signature);
    }

    public function testNonSecureCancelRefundCaptureAndQuery(): void
    {
        $success = '<GVPSResponse><Transaction><Response><Code>00</Code><ReasonCode>00</ReasonCode></Response><RetrefNum>RRN-1</RetrefNum><AuthCode>A1</AuthCode></Transaction></GVPSResponse>';
        $query = '<GVPSResponse><Order><OrderInqResult><Status>APPROVED</Status></OrderInqResult></Order><Transaction><Response><Code>00</Code><ReasonCode>00</ReasonCode></Response><RetrefNum>RRN-1</RetrefNum></Transaction></GVPSResponse>';

        $this->transport
            ->reply(new Http\Response(200, $success))
            ->reply(new Http\Response(200, $query))
            ->reply(new Http\Response(200, $success))
            ->reply(new Http\Response(200, $success))
            ->reply(new Http\Response(200, $success));

        $vpos = $this->gateway();

        $authorized = $vpos->pay($this->payment('S-NS-1', secure: false, capture: false));
        self::assertTrue($authorized->authorized());

        $queried = $vpos->query('S-NS-1');
        self::assertSame(Status::PAID, $queried->status);

        $captured = $vpos->capture('S-NS-1', Money::of('149.90', Currency::TRY), reference: 'RRN-1');
        self::assertTrue($captured->paid());

        $refunded = $vpos->refund('S-NS-1', Money::of('50.00', Currency::TRY), reference: 'RRN-1');
        self::assertSame(Status::REFUNDED, $refunded->status);

        $cancelled = $vpos->cancel('S-NS-1', reference: 'RRN-1');
        self::assertSame(Status::CANCELLED, $cancelled->status);
    }

    public function testCancelWithoutReferenceThrowsConfigurationException(): void
    {
        $vpos = $this->gateway();

        $this->expectException(Config::class);
        $vpos->cancel('S-NO-REF');
    }
}
