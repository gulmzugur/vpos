<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\VakifKatilim;

use Vpos\Driver\VakifKatilim\Signer;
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
    private const MERCHANT = '1';
    private const USERNAME = 'vkapi';
    private const PASSWORD = 'vkpassword';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('vakif-katilim', [
            'merchant' => ['id' => self::MERCHANT],
            'customer' => ['id' => '1000'],
            'username' => self::USERNAME,
            'password' => self::PASSWORD,
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-VK-1'): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            redirect: 'https://site.test/odeme/donus',
        );
    }

    private function html(): void
    {
        $this->transport->reply(new Http\Response(200, '<html><body><form>VK 3DS</form></body></html>'));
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
            '<VPosTransactionResponseContract><ResponseCode>%s</ResponseCode><ResponseMessage>OK</ResponseMessage><MerchantOrderId>%s</MerchantOrderId><MD>VK-MD-1</MD><VPosMessage><Amount>%s</Amount><HashData>%s</HashData></VPosMessage></VPosTransactionResponseContract>',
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
        $this->transport->reply(new Http\Response(200, '<VPosTransactionResponseContract><ResponseCode>00</ResponseCode><OrderId>VK-99</OrderId><ProvisionNumber>VK001</ProvisionNumber></VPosTransactionResponseContract>'));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('VK-99', $result->reference);

        return $result;
    }

    protected function decline(): Result
    {
        $this->html();
        $this->transport->reply(new Http\Response(200, '<VPosTransactionResponseContract><ResponseCode>51</ResponseCode><ResponseMessage>Yetersiz bakiye</ResponseMessage></VPosTransactionResponseContract>'));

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

        $result = $vpos->complete($init->pending, $this->notification($init->pending, signature: 'SAHTE'));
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

    public function testCancelAndRefund(): void
    {
        $ok = '<VPosTransactionResponseContract><ResponseCode>00</ResponseCode><OrderId>VK-1</OrderId></VPosTransactionResponseContract>';
        $this->transport
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok));

        $vpos = $this->gateway();
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-1', Money::of('149.90', Currency::TRY), reference: 'VK-1')->status);
        self::assertSame(Status::REFUNDED, $vpos->refund('S-1', Money::of('50.00', Currency::TRY), reference: 'VK-1')->status);
    }

    public function testQuery(): void
    {
        $approval = '<VPosTransactionResponseContract><ResponseCode>00</ResponseCode><VPosOrderData><OrderContract>'
            . '<ResponseCode>00</ResponseCode><OrderId>VK-Q1</OrderId><ProvNumber>PRV1</ProvNumber><LastOrderStatus>1</LastOrderStatus>'
            . '</OrderContract></VPosOrderData></VPosTransactionResponseContract>';
        $partial = '<VPosTransactionResponseContract><ResponseCode>00</ResponseCode><VPosOrderData><OrderContract>'
            . '<ResponseCode>00</ResponseCode><OrderId>VK-Q2</OrderId><LastOrderStatus>5</LastOrderStatus>'
            . '</OrderContract></VPosOrderData></VPosTransactionResponseContract>';
        $cancel = '<VPosTransactionResponseContract><ResponseCode>00</ResponseCode><VPosOrderData><OrderContract>'
            . '<ResponseCode>00</ResponseCode><OrderId>VK-Q3</OrderId><LastOrderStatus>6</LastOrderStatus>'
            . '</OrderContract></VPosOrderData></VPosTransactionResponseContract>';

        $this->transport
            ->reply(new Http\Response(200, $approval))
            ->reply(new Http\Response(200, $partial))
            ->reply(new Http\Response(200, $cancel));

        $vpos = $this->gateway();
        $paid = $vpos->query('S-Q1');
        self::assertSame(Status::PAID, $paid->status);
        self::assertSame('VK-Q1', $paid->transaction);
        self::assertSame(Status::PARTIAL, $vpos->query('S-Q2')->status);
        self::assertSame(Status::CANCELLED, $vpos->query('S-Q3')->status);
    }
}
