<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Nestpay;

use Vpos\Driver\Nestpay\Signer;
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
    private const KEY = 'TEST_STORE_KEY_123';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('isbank', [
            'client' => ['id' => '700655000200'],
            'username' => 'ISBANKAPI',
            'password' => 'ISBANK07',
            'store' => ['key' => self::KEY],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-NP-1', bool $secure = true, bool $capture = true): Request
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
            'clientid' => '700655000200',
            'oid' => $pending->order,
            'amount' => $pending->amount->format(),
            'currency' => $pending->amount->currency->numeric(),
            'mdStatus' => '1',
            'md' => 'MD-TOKEN-123',
            'xid' => 'XID-TOKEN-123',
            'eci' => '05',
            'cavv' => 'CAVV-TOKEN-123',
            'rnd' => 'RANDOM123',
            'clientIp' => '127.0.0.1',
            'nationalidno' => '11111111111',
        ], $overrides);

        $data['HASH'] = Signer::hashV3($data, self::KEY);

        return $data;
    }

    protected function approval(): Result
    {
        $this->transport->reply(new Http\Response(200, <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<CC5Response>
    <OrderId>S-OK</OrderId>
    <Response>Approved</Response>
    <AuthCode>123456</AuthCode>
    <HostRefNum>636012345678</HostRefNum>
    <ProcReturnCode>00</ProcReturnCode>
    <TransId>26360-TX-001</TransId>
</CC5Response>
XML));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);
        self::assertNotNull($init->action);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('26360-TX-001', $result->transaction);
        self::assertSame('123456', $result->auth);
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function decline(): Result
    {
        $this->transport->reply(new Http\Response(200, <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<CC5Response>
    <OrderId>S-DEC</OrderId>
    <Response>Declined</Response>
    <ProcReturnCode>51</ProcReturnCode>
    <ErrMsg>Yetersiz bakiye</ErrMsg>
</CC5Response>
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
            'mdStatus' => '0',
            'mdErrorMsg' => '3D doğrulama başarısız',
        ]));

        // 3D başarısız olduğunda provizyon isteği gönderilmemeli
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function forgery(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SIG'));
        self::assertNotNull($init->pending);

        $callback = $this->notification($init->pending);
        $callback['HASH'] = 'sahte-hash-degeri';

        $result = $vpos->complete($init->pending, $callback);
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function tampering(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-AMT'));
        self::assertNotNull($init->pending);

        $callback = $this->notification($init->pending, ['amount' => '1.00']);

        $result = $vpos->complete($init->pending, $callback);
        self::assertSame(0, $this->transport->count());

        return $result;
    }

    protected function duplicate(): array
    {
        $this->transport->reply(new Http\Response(200, <<<'XML'
<CC5Response>
    <OrderId>S-DUP</OrderId>
    <Response>Approved</Response>
    <ProcReturnCode>00</ProcReturnCode>
    <TransId>TX-DUP-1</TransId>
</CC5Response>
XML));
        $this->transport->reply(new Http\Response(200, <<<'XML'
<CC5Response>
    <OrderId>S-DUP</OrderId>
    <Response>Error</Response>
    <ProcReturnCode>99</ProcReturnCode>
    <ErrMsg>OrderId already exists</ErrMsg>
    <Extra><ERRORCODE>CORE-2009</ERRORCODE></Extra>
</CC5Response>
XML));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DUP'));
        self::assertNotNull($init->pending);

        $callback = $this->notification($init->pending);
        $first = $vpos->complete($init->pending, $callback);
        $second = $vpos->complete($init->pending, $callback);

        return [$first, $second];
    }

    protected function timeout(): Result
    {
        $this->transport->fail(new Network('Operation timed out', timeout: true, sent: true));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TO'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        // Zaman aşımında otomatik tekrar edilmez
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function unmapped(): Result
    {
        $this->transport->reply(new Http\Response(200, <<<'XML'
<CC5Response>
    <OrderId>S-UNM</OrderId>
    <Response>Declined</Response>
    <ProcReturnCode>77</ProcReturnCode>
    <ErrMsg>Bilinmeyen banka kodu</ErrMsg>
</CC5Response>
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

    public function testHashV3FixtureEscapesPipesAndBackslashes(): void
    {
        $hash = Signer::hashV3([
            'oid' => 'S|1\\2',
            'amount' => '100.00',
            'HASH' => 'ignored',
            'encoding' => 'utf-8',
            'nationalidno' => 'ignored',
        ], 'KEY|1');

        $expected = '100.00|S\\|1\\\\2|KEY\\|1';
        self::assertSame(base64_encode(hash('sha512', $expected, true)), $hash);
    }

    public function testHalf3DIsRejectedByDefault(): void
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-HALF'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, ['mdStatus' => '2']));

        self::assertTrue($result->failed());
        self::assertSame(Code::THREEDS, $result->error?->code);
        self::assertSame(0, $this->transport->count());
    }

    public function testNonSecureCancelRefundCaptureAndQuery(): void
    {
        $this->transport
            ->reply(new Http\Response(200, '<CC5Response><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode><TransId>TX-1</TransId></CC5Response>'))
            ->reply(new Http\Response(200, '<CC5Response><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode><Extra><TRANS_STAT>S</TRANS_STAT></Extra></CC5Response>'))
            ->reply(new Http\Response(200, '<CC5Response><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode></CC5Response>'))
            ->reply(new Http\Response(200, '<CC5Response><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode></CC5Response>'))
            ->reply(new Http\Response(200, '<CC5Response><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode></CC5Response>'));

        $vpos = $this->gateway();
        $authorized = $vpos->pay($this->payment('S-NS-1', secure: false, capture: false));
        self::assertTrue($authorized->authorized());

        $queried = $vpos->query('S-NS-1');
        self::assertSame(Status::PAID, $queried->status);

        $captured = $vpos->capture('S-NS-1', Money::of('149.90', Currency::TRY));
        self::assertTrue($captured->paid());

        $refunded = $vpos->refund('S-NS-1', Money::of('50.00', Currency::TRY));
        self::assertSame(Status::REFUNDED, $refunded->status);

        $cancelled = $vpos->cancel('S-NS-1');
        self::assertSame(Status::CANCELLED, $cancelled->status);
    }

    public function testAllTwelveNestpayProvidersAreRegistered(): void
    {
        $providers = Vpos::providers();
        $expected = [
            'isbank',
            'halkbank',
            'ziraat-nestpay',
            'teb',
            'sekerbank',
            'ing',
            'anadolubank',
            'alternatifbank',
            'turkiyefinans',
            'cardplus',
            'akbank-nestpay',
            'qnb-nestpay',
        ];

        foreach ($expected as $slug) {
            self::assertArrayHasKey($slug, $providers);
        }
    }
}
