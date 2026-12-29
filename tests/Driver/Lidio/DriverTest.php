<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Lidio;

use Vpos\Driver\Lidio\Signer;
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
    private const KEY = 'LIDIO_MERCHANT_KEY_123';
    private const EMAIL = 'test@site.test';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('lidio', [
            'merchant' => ['code' => 'TEST_MERCHANT', 'key' => self::KEY],
            'api' => ['key' => 'LIDIO_API_KEY_SECRET'],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-LIDIO-1', bool $secure = true): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            redirect: 'https://site.test/odeme/donus',
            secure: $secure,
            email: self::EMAIL,
        );
    }

    private function initialize(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'result' => 'RedirectFormCreated',
            'redirectForm' => '<form>Lidio 3DS</form>',
            'paymentInfo' => ['systemTransId' => 'SYS-LIDIO-999'],
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        $order = $overrides['OrderId'] ?? $pending->order;
        $total = $overrides['TotalAmount'] ?? $pending->amount->format();
        $result = $overrides['Result'] ?? '3DSuccess';

        $hash = Signer::returnHash($order, self::KEY, $total, $result, self::EMAIL);

        return array_merge([
            'OrderId' => $order,
            'SystemTransId' => $pending->reference ?? 'SYS-LIDIO-999',
            'Result' => $result,
            'TotalAmount' => $total,
            'InstallmentCount' => '0',
            'MDStatus' => '1',
            'Hash' => $hash,
        ], $overrides);
    }

    protected function approval(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'result' => 'Success',
            'resultDetail' => 'Success',
            'paymentInfo' => [
                'systemTransId' => 'SYS-LIDIO-999',
                'amountProcessed' => 149.90,
            ],
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);
        self::assertSame('<form>Lidio 3DS</form>', $init->action?->html);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('SYS-LIDIO-999', $result->transaction);

        return $result;
    }

    protected function decline(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'result' => 'Refused',
            'resultDetail' => 'Refused',
            'resultMessage' => 'Banka işlemi reddetti',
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

        return $vpos->complete($init->pending, $this->notification($init->pending, [
            'Result' => '3DFailed',
            'MDStatus' => '0',
        ]));
    }

    protected function forgery(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-FORGED'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, [
            'Hash' => 'SAHTE_HASH=',
        ]));
    }

    protected function tampering(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TAMPER'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, [
            'TotalAmount' => '1.00',
        ]));
    }

    protected function duplicate(): array
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'result' => 'Success',
            'paymentInfo' => ['systemTransId' => 'SYS-LIDIO-999', 'amountProcessed' => 149.90],
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'result' => 'Refused',
            'resultDetail' => 'DuplicateOrderId',
            'resultMessage' => 'Sipariş zaten tamamlandı',
        ], JSON_THROW_ON_ERROR)));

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
        $this->transport->fail(new Network('Zaman aşımı', timeout: true, sent: true));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TO'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame(2, $this->transport->count());

        return $result;
    }

    protected function unmapped(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'result' => 'Refused',
            'resultDetail' => 'CustomBankError999',
            'resultMessage' => 'Bilinmeyen hata',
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
        $this->transport->reply(new Http\Response(200, json_encode([
            'result' => 'Success',
            'paymentInfo' => ['systemTransId' => 'SYS-NS-1'],
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['result' => 'Success'], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['result' => 'Success'], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'result' => 'Success',
            'paymentInfo' => ['systemTransId' => 'SYS-NS-1', 'isCancelled' => false, 'isRefunded' => false],
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('S-NS', secure: false))->paid());
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-CAN')->status);
        self::assertSame(Status::REFUNDED, $vpos->refund('S-REF', Money::of('50.00', Currency::TRY))->status);
        self::assertSame(Status::PAID, $vpos->query('S-Q')->status);
    }

    public function testChargeRecurring(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'result' => 'Success',
            'paymentInfo' => ['systemTransId' => 'SYS-REC-1'],
        ], JSON_THROW_ON_ERROR)));

        $result = $this->gateway()->recur(new Request(
            order: 'S-REC-1',
            amount: Money::of('99.00', Currency::TRY),
            token: 'CARD-TOK-99',
            email: self::EMAIL,
        ));

        self::assertTrue($result->paid());
        self::assertSame('SYS-REC-1', $result->transaction);
    }
}
