<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Ahlpay;

use Vpos\Driver\Ahlpay\Signer;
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
    private const KEY = 'AHLPAY_HASH_PASS_123';
    private const MERCHANT = '9001';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('ahlpay', [
            'member' => ['id' => '1'],
            'email' => 'merchant@ahlpay.test',
            'password' => 'ahl_pass',
            'store' => ['key' => self::KEY],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-AHL-1', bool $secure = true): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            redirect: 'https://site.test/odeme/donus',
            secure: $secure,
        );
    }

    private function authenticate(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'isSuccess' => true,
            'data' => [
                'token' => 'JWT-AHL-123',
                'tokenType' => 'Bearer',
                'merchantId' => (int) self::MERCHANT,
            ],
        ], JSON_THROW_ON_ERROR)));
    }

    private function initialize(): void
    {
        $this->authenticate();
        $this->transport->reply(new Http\Response(200, json_encode([
            'isSuccess' => true,
            'data' => '<html><body>Ahlpay 3DS</body></html>',
        ], JSON_THROW_ON_ERROR)));
    }

    private function inquiry(string $amount = '14990'): void
    {
        $this->authenticate();
        $this->transport->reply(new Http\Response(200, json_encode([
            'isSuccess' => true,
            'data' => [
                'authCode' => 'AHL001',
                'totalAmount' => $amount,
            ],
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        $rnd = $pending->reference ?? ('RND' . $pending->order);
        $hash = Signer::hash(
            self::KEY,
            $rnd,
            $pending->order,
            (string) $pending->amount->amount,
            self::MERCHANT,
        );

        return array_merge([
            'orderId' => $pending->order,
            'rnd' => $rnd,
            'mdStatus' => '1',
            'hash' => $hash,
        ], $overrides);
    }

    protected function approval(): Result
    {
        $this->initialize();
        $this->inquiry();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('AHL001', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->initialize();
        $this->authenticate();
        $this->transport->reply(new Http\Response(200, json_encode([
            'isSuccess' => false,
            'responseCode' => '51',
            'message' => 'Yetersiz bakiye',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DEC'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function rejection(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3DF'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, ['mdStatus' => '0']));
    }

    protected function forgery(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-FORGED'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, ['hash' => 'SAHTE_HASH']));
    }

    protected function tampering(): Result
    {
        $this->initialize();
        $this->inquiry('100');

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TAMPER'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function duplicate(): array
    {
        $this->initialize();
        $this->inquiry();
        $this->inquiry();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DUP'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);

        return [
            $vpos->complete($init->pending, $cb),
            $vpos->complete($init->pending, $cb),
        ];
    }

    protected function timeout(): Result
    {
        $this->initialize();
        $this->authenticate();
        $this->transport->fail(new Network('Zaman aşımı', timeout: true, sent: true));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TO'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame(4, $this->transport->count());

        return $result;
    }

    protected function unmapped(): Result
    {
        $this->initialize();
        $this->authenticate();
        $this->transport->reply(new Http\Response(200, json_encode([
            'isSuccess' => false,
            'responseCode' => '888',
            'message' => 'Bilinmeyen hata',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNMAP'));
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

    public function testNon3DCancelRefundAndQuery(): void
    {
        $this->authenticate();
        $this->transport->reply(new Http\Response(200, json_encode([
            'isSuccess' => true,
            'data' => ['authCode' => 'NS-AHL'],
        ], JSON_THROW_ON_ERROR)));

        $this->authenticate();
        $this->transport->reply(new Http\Response(200, json_encode(['isSuccess' => true], JSON_THROW_ON_ERROR)));

        $this->authenticate();
        $this->transport->reply(new Http\Response(200, json_encode(['isSuccess' => true], JSON_THROW_ON_ERROR)));

        $this->inquiry();

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('S-NS', secure: false))->paid());
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-CAN')->status);
        self::assertSame(Status::REFUNDED, $vpos->refund('S-REF', Money::of('50.00', Currency::TRY))->status);
        self::assertSame(Status::PAID, $vpos->query('S-Q')->status);
    }

    public function testInstallments(): void
    {
        $this->authenticate();
        $this->transport->reply(new Http\Response(200, json_encode([
            'isSuccess' => true,
            'data' => [
                ['installmentNumber' => 3, 'totalAmount' => '105.00', 'cardProgram' => 'Bonus'],
            ],
        ], JSON_THROW_ON_ERROR)));

        $list = $this->gateway()->installments('979200', Money::of('100.00', Currency::TRY));
        self::assertCount(1, $list);
        self::assertSame(3, $list[0]->count);
        self::assertSame(10500, $list[0]->total->amount);
    }
}
