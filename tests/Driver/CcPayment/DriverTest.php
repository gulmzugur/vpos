<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\CcPayment;

use Vpos\Driver\CcPayment\Signer;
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
    private const SECRET = 'CCPAYMENT_APP_SECRET_123';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('sipay', [
            'app' => ['id' => 'APP-ID-1', 'secret' => self::SECRET],
            'merchant' => ['key' => '$2y$10$MERCHANTKEY'],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-CC-1', bool $secure = true): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            redirect: 'https://site.test/odeme/donus',
            secure: $secure,
        );
    }

    private function token(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'status_code' => 100,
            'data' => ['token' => 'BEARER-TOKEN-123'],
        ], JSON_THROW_ON_ERROR)));
    }

    private function initialize(): void
    {
        $this->token();
        $this->transport->reply(new Http\Response(200, '<html><body>CCPayment 3DS</body></html>'));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        $key = Signer::encrypt(
            implode('|', ['1', $pending->amount->format(), '949', $pending->order, 'ORD-REMOTE-1']),
            self::SECRET,
        );

        return array_merge([
            'invoice_id' => $pending->order,
            'order_id' => 'ORD-REMOTE-1',
            'amount' => $pending->amount->format(),
            'currency_code' => $pending->amount->currency->value,
            'md_status' => '1',
            'hash_key' => $key,
        ], $overrides);
    }

    protected function approval(): Result
    {
        $this->initialize();
        $this->token();
        $this->transport->reply(new Http\Response(200, json_encode([
            'status_code' => 100,
            'data' => ['order_id' => 'ORD-REMOTE-1', 'auth_code' => 'CC001'],
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('CC001', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->initialize();
        $this->token();
        $this->transport->reply(new Http\Response(200, json_encode([
            'status_code' => 51,
            'status_description' => 'Yetersiz bakiye',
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
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3D'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, ['md_status' => '0']));
        self::assertSame(2, $this->transport->count());

        return $result;
    }

    protected function forgery(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SIG'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, ['hash_key' => 'sahte:key:veri']));
        self::assertSame(2, $this->transport->count());

        return $result;
    }

    protected function tampering(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-AMT'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, ['amount' => '1.00']));
        self::assertSame(2, $this->transport->count());

        return $result;
    }

    protected function duplicate(): array
    {
        $this->initialize();
        $this->token();
        $this->transport->reply(new Http\Response(200, json_encode(['status_code' => 100, 'data' => ['auth_code' => 'A1']], JSON_THROW_ON_ERROR)));
        $this->token();
        $this->transport->reply(new Http\Response(200, json_encode(['status_code' => 69, 'status_description' => 'Already completed'], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DUP'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);

        return [$vpos->complete($init->pending, $cb), $vpos->complete($init->pending, $cb)];
    }

    protected function timeout(): Result
    {
        $this->initialize();
        $this->token();
        $this->transport->fail(new Network('Timed out', timeout: true, sent: true));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TO'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function unmapped(): Result
    {
        $this->initialize();
        $this->token();
        $this->transport->reply(new Http\Response(200, json_encode(['status_code' => 999, 'status_description' => 'Özel hata'], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNM'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function secrets(): array
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SEC'));
        self::assertNotNull($init->pending);

        return [
            'pending' => $init->pending->array(),
            'pan' => self::PAN,
            'cvv' => self::CVV,
        ];
    }

    public function testAllSevenProvidersRegisteredAndRefundCancel(): void
    {
        $providers = Vpos::providers();
        foreach (['sipay', 'qnbpay', 'halkode', 'vepara', 'paybull', 'parolapara', 'iqmoney'] as $slug) {
            self::assertArrayHasKey($slug, $providers);
        }

        $this->token();
        $this->transport->reply(new Http\Response(200, json_encode(['status_code' => 100], JSON_THROW_ON_ERROR)));
        $this->token();
        $this->transport->reply(new Http\Response(200, json_encode(['status_code' => 100], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        self::assertSame(Status::REFUNDED, $vpos->refund('S-1', Money::of('50.00', Currency::TRY))->status);
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-1')->status);
    }

    public function testQuery(): void
    {
        $this->token();
        $this->transport->reply(new Http\Response(200, json_encode([
            'status_code' => 100,
            'transaction_status' => 'Completed',
            'order_id' => 'CC-ORD-1',
            'transaction_id' => 'CC-TX-1',
            'total_refunded_amount' => 0,
            'transaction_amount' => 149.90,
        ], JSON_THROW_ON_ERROR)));

        $this->token();
        $this->transport->reply(new Http\Response(200, json_encode([
            'status_code' => 100,
            'transaction_status' => 'Completed',
            'order_id' => 'CC-ORD-2',
            'total_refunded_amount' => 50,
            'transaction_amount' => 150,
        ], JSON_THROW_ON_ERROR)));

        $this->token();
        $this->transport->reply(new Http\Response(200, json_encode([
            'status_code' => 32,
            'status_description' => 'Geçersiz fatura kimliği',
            'transaction_status' => 'Failed',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $paid = $vpos->query('S-Q1');
        self::assertSame(Status::PAID, $paid->status);
        self::assertSame('CC-TX-1', $paid->transaction);
        self::assertSame(Status::PARTIAL, $vpos->query('S-Q2')->status);
        self::assertSame(Status::FAILED, $vpos->query('S-Q3')->status);
    }
}
