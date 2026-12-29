<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\KuveytTurk;

use Vpos\Driver\KuveytTurk\Signer;
use Vpos\Enum\Code;
use Vpos\Enum\Currency;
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
    private const MERCHANT = '496';
    private const USERNAME = 'apitest';
    private const PASSWORD = 'test123';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('kuveytturk', [
            'merchant' => ['id' => self::MERCHANT],
            'customer' => ['id' => '400235'],
            'username' => self::USERNAME,
            'password' => self::PASSWORD,
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-KT-1'): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            redirect: 'https://site.test/odeme/donus',
            ip: '127.0.0.1',
        );
    }

    private function html(): void
    {
        $this->transport->reply(new Http\Response(200, '<html><body><form>KT 3DS</form></body></html>'));
    }

    /**
     * @return array{AuthenticationResponse: string}
     */
    private function notification(
        Pending $pending,
        string $code = '00',
        ?string $total = null,
        ?string $signature = null,
    ): array {
        $amount = $total ?? (string) $pending->amount->amount;
        $success = (string) ($pending->context['okUrl'] ?? '');
        $failure = (string) ($pending->context['failUrl'] ?? '');

        $hash = $signature ?? Signer::hashData(
            self::MERCHANT,
            $pending->order,
            (string) $pending->amount->amount,
            $success,
            $failure,
            self::USERNAME,
            self::PASSWORD,
        );

        $xml = sprintf(
            '<VPosTransactionResponseContract><ResponseCode>%s</ResponseCode><ResponseMessage>OK</ResponseMessage><MerchantOrderId>%s</MerchantOrderId><MD>KT-MD-123</MD><VPosMessage><Amount>%s</Amount><CurrencyCode>0949</CurrencyCode><HashData>%s</HashData></VPosMessage></VPosTransactionResponseContract>',
            $code,
            $pending->order,
            $amount,
            $hash,
        );

        return ['AuthenticationResponse' => urlencode($xml)];
    }

    protected function approval(): Result
    {
        $this->html();
        $this->transport->reply(new Http\Response(200, <<<'XML'
<VPosTransactionResponseContract>
    <ResponseCode>00</ResponseCode>
    <OrderId>987654</OrderId>
    <ProvisionNumber>KT0001</ProvisionNumber>
    <RRN>636099887766</RRN>
</VPosTransactionResponseContract>
XML));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('KT0001', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->html();
        $this->transport->reply(new Http\Response(200, <<<'XML'
<VPosTransactionResponseContract>
    <ResponseCode>51</ResponseCode>
    <ResponseMessage>Yetersiz bakiye</ResponseMessage>
</VPosTransactionResponseContract>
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
        $this->html();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3D'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, code: 'ThreeDError'));
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function forgery(): Result
    {
        $this->html();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SIG'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, signature: 'SAHTE_HASH'));
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function tampering(): Result
    {
        $this->html();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-AMT'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, total: '100'));
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function duplicate(): array
    {
        $this->html();
        $this->transport->reply(new Http\Response(200, '<VPosTransactionResponseContract><ResponseCode>00</ResponseCode><OrderId>1</OrderId></VPosTransactionResponseContract>'));
        $this->transport->reply(new Http\Response(200, '<VPosTransactionResponseContract><ResponseCode>05</ResponseCode><ResponseMessage>Duplicate</ResponseMessage></VPosTransactionResponseContract>'));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DUP'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);

        return [$vpos->complete($init->pending, $cb), $vpos->complete($init->pending, $cb)];
    }

    protected function timeout(): Result
    {
        $this->html();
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
        $this->html();
        $this->transport->reply(new Http\Response(200, '<VPosTransactionResponseContract><ResponseCode>9999</ResponseCode><ResponseMessage>Özel hata</ResponseMessage></VPosTransactionResponseContract>'));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNM'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function secrets(): array
    {
        $this->html();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SEC'));
        self::assertNotNull($init->pending);

        return [
            'pending' => $init->pending->array(),
            'pan' => self::PAN,
            'cvv' => self::CVV,
        ];
    }

    public function testWcfSoapCancelRefundAndQuery(): void
    {
        $this->transport->reply(new Http\Response(
            200,
            '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><SaleReversalResponse><SaleReversalResult><Success>true</Success><Value><ResponseCode>00</ResponseCode></Value></SaleReversalResult></SaleReversalResponse></s:Body></s:Envelope>',
        ));
        $this->transport->reply(new Http\Response(
            200,
            '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><PartialDrawbackResponse><PartialDrawbackResult><Success>true</Success><Value><ResponseCode>00</ResponseCode></Value></PartialDrawbackResult></PartialDrawbackResponse></s:Body></s:Envelope>',
        ));
        $this->transport->reply(new Http\Response(
            200,
            '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><GetMerchantOrderDetailResponse><GetMerchantOrderDetailResult><Success>true</Success><Value><OrderContract><OrderId>9001</OrderId><OrderStatus>1</OrderStatus><ProvisionNumber>KT001</ProvisionNumber></OrderContract></Value></GetMerchantOrderDetailResult></GetMerchantOrderDetailResponse></s:Body></s:Envelope>',
        ));

        $vpos = $this->gateway();
        self::assertSame(\Vpos\Enum\Status::CANCELLED, $vpos->cancel('S-CAN', Money::of('149.90', Currency::TRY), '9001')->status);
        self::assertSame(\Vpos\Enum\Status::REFUNDED, $vpos->refund('S-REF', Money::of('50.00', Currency::TRY), '9001')->status);

        $q = $vpos->query('S-Q');
        self::assertSame(\Vpos\Enum\Status::PAID, $q->status);
        self::assertSame('9001', $q->transaction);
        self::assertSame('KT001', $q->auth);
    }
}
