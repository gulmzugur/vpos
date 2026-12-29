<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\PayFlex;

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

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('vakifbank', [
            'merchant' => ['id' => '000000000111111'],
            'password' => 'TESTPASS',
            'terminal' => ['number' => 'VP000001'],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-VB-1', bool $secure = true, bool $capture = true): Request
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

    private function enroll(): void
    {
        $this->transport->reply(new Http\Response(200, <<<'XML'
<IPaySecure>
    <Message>
        <VERes>
            <Status>Y</Status>
            <PaReq>PAREQ_TOKEN</PaReq>
            <ACSUrl>https://acs.vakifbank.test/3ds</ACSUrl>
            <TermUrl>https://site.test/odeme/donus</TermUrl>
            <MD>MD_TOKEN</MD>
        </VERes>
    </Message>
</IPaySecure>
XML));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        return array_merge([
            'VerifyEnrollmentRequestId' => (string) $pending->reference,
            'SessionInfo' => $pending->order,
            'PurchAmount' => (string) $pending->amount->amount,
            'PurchCurrency' => $pending->amount->currency->numeric(),
            'Status' => 'Y',
            'Eci' => '05',
            'Cavv' => 'CAVV_TOKEN',
        ], $overrides);
    }

    protected function approval(): Result
    {
        $this->enroll();
        $this->transport->reply(new Http\Response(200, <<<'XML'
<VposResponse>
    <ResultCode>0000</ResultCode>
    <TransactionId>VB-TX-001</TransactionId>
    <AuthCode>VB001</AuthCode>
</VposResponse>
XML));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('VB-TX-001', $result->transaction);

        return $result;
    }

    protected function decline(): Result
    {
        $this->enroll();
        $this->transport->reply(new Http\Response(200, <<<'XML'
<VposResponse>
    <ResultCode>0051</ResultCode>
    <ResultDetail>Yetersiz bakiye</ResultDetail>
</VposResponse>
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
        $this->enroll();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3D'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, ['Status' => 'N']));
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function forgery(): Result
    {
        $this->enroll();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SIG'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, [
            'VerifyEnrollmentRequestId' => 'forged-verify-id',
        ]));
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function tampering(): Result
    {
        $this->enroll();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-AMT'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, [
            'PurchAmount' => '100',
        ]));
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function duplicate(): array
    {
        $this->enroll();
        $this->transport->reply(new Http\Response(200, '<VposResponse><ResultCode>0000</ResultCode><TransactionId>T1</TransactionId></VposResponse>'));
        $this->transport->reply(new Http\Response(200, '<VposResponse><ResultCode>1061</ResultCode><ResultDetail>Aynı sipariş numarasıyla işlem mevcut</ResultDetail></VposResponse>'));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DUP'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);

        return [$vpos->complete($init->pending, $cb), $vpos->complete($init->pending, $cb)];
    }

    protected function timeout(): Result
    {
        $this->enroll();
        $this->transport->fail(new Network('Timed out', timeout: true, sent: true));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TO'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame(2, $this->transport->count());

        return $result;
    }

    protected function unmapped(): Result
    {
        $this->enroll();
        $this->transport->reply(new Http\Response(200, '<VposResponse><ResultCode>9999</ResultCode><ResultDetail>Bilinmeyen hata</ResultDetail></VposResponse>'));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNM'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function secrets(): array
    {
        $this->enroll();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SEC'));
        self::assertNotNull($init->pending);

        return [
            'pending' => $init->pending->array(),
            'pan' => self::PAN,
            'cvv' => self::CVV,
        ];
    }

    public function testManagementOperationsAndZiraatPayFlexProvider(): void
    {
        $ok = '<VposResponse><ResultCode>0000</ResultCode><TransactionId>VB-1</TransactionId><AuthCode>A1</AuthCode></VposResponse>';

        $this->transport
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok));

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('S-M1', secure: false, capture: false))->authorized());
        self::assertTrue($vpos->capture('S-M1', Money::of('149.90', Currency::TRY), reference: 'VB-1')->paid());
        self::assertSame(Status::REFUNDED, $vpos->refund('S-M1', Money::of('50.00', Currency::TRY), reference: 'VB-1')->status);
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-M1', reference: 'VB-1')->status);

        self::assertArrayHasKey('ziraat-payflex', Vpos::providers());
    }

    public function testQuery(): void
    {
        $approval = '<SearchResponse><ResponseInfo><ResponseCode>0000</ResponseCode><ResponseMessage>OK</ResponseMessage></ResponseInfo>'
            . '<TransactionSearchResultInfo><TransactionSearchResultInfo>'
            . '<ResultCode>0000</ResultCode><TransactionId>PF-TX1</TransactionId><AuthCode>PF-A1</AuthCode>'
            . '<TransactionType>Sale</TransactionType><IsCanceled>false</IsCanceled><IsReversed>false</IsReversed><IsRefunded>false</IsRefunded>'
            . '</TransactionSearchResultInfo></TransactionSearchResultInfo></SearchResponse>';

        $refunded = '<SearchResponse><ResponseInfo><ResponseCode>0000</ResponseCode></ResponseInfo>'
            . '<TransactionSearchResultInfo><TransactionSearchResultInfo>'
            . '<ResultCode>0000</ResultCode><TransactionId>PF-TX2</TransactionId>'
            . '<TransactionType>Sale</TransactionType><IsCanceled>false</IsCanceled><IsReversed>false</IsReversed><IsRefunded>true</IsRefunded>'
            . '</TransactionSearchResultInfo></TransactionSearchResultInfo></SearchResponse>';

        $this->transport
            ->reply(new Http\Response(200, $approval))
            ->reply(new Http\Response(200, $refunded));

        $vpos = $this->gateway();
        $paid = $vpos->query('S-PF1');
        self::assertSame(Status::PAID, $paid->status);
        self::assertSame('PF-TX1', $paid->transaction);
        self::assertSame(Status::REFUNDED, $vpos->query('S-PF2')->status);
    }
}
