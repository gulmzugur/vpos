<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Moka;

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
    private const CODE = 'MOKA-CODE-FOR-HASH-999';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('moka', [
            'dealer' => ['code' => '21854'],
            'username' => 'moka_user',
            'password' => 'moka_pass',
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-MOKA-1', bool $secure = true): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            redirect: 'https://site.test/odeme/donus',
            secure: $secure,
        );
    }

    private function initialize(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'ResultCode' => 'Success',
            'Data' => [
                'Url' => 'https://service.refmoka.com/3ds/start/ABC',
                'CodeForHash' => self::CODE,
            ],
        ], JSON_THROW_ON_ERROR)));
    }

    private function detail(string $amount = '149.90'): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'ResultCode' => 'Success',
            'Data' => [
                'IsSuccessful' => true,
                'PaymentDetail' => [
                    'DealerPaymentId' => 'MOKA-PAY-1',
                    'Amount' => $amount,
                    'Status' => 2,
                    'TrxStatus' => 1,
                ],
            ],
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, bool $ok = true, array $overrides = []): array
    {
        $hash = hash('sha256', self::CODE . ($ok ? 'T' : 'F'));

        return array_merge([
            'OtherTrxCode' => $pending->order,
            'trxCode' => 'TRX-MOKA-1',
            'isSuccessful' => $ok ? 'True' : 'False',
            'hashValue' => $hash,
        ], $overrides);
    }

    protected function approval(): Result
    {
        $this->initialize();
        $this->detail();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);
        self::assertSame('GET', $init->action?->method);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('TRX-MOKA-1', $result->transaction);

        return $result;
    }

    protected function decline(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DEC'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, false, [
            'resultCode' => '001',
            'resultMessage' => 'Yetersiz bakiye',
        ]));
    }

    protected function rejection(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3DF'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, false, [
            'resultCode' => 'PaymentDealer.DoDirectPaymentThreeD.ThreeDError',
            'resultMessage' => '3D doğrulama hatası',
        ]));
    }

    protected function forgery(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-FORGED'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);
        $cb['hashValue'] = 'sahte_hash_degeri';

        return $vpos->complete($init->pending, $cb);
    }

    protected function tampering(): Result
    {
        $this->initialize();
        $this->detail('1.00');

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TAMPER'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function duplicate(): array
    {
        $this->initialize();
        $this->detail();
        $this->detail();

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

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNMAP'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, false, [
            'resultCode' => 'MOKA_UNKNOWN_999',
            'resultMessage' => 'Bilinmeyen hata',
        ]));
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
            'ResultCode' => 'Success',
            'Data' => ['IsSuccessful' => true, 'VirtualPosOrderId' => 'VPO-1'],
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'ResultCode' => 'Success',
            'Data' => ['IsSuccessful' => true],
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'ResultCode' => 'Success',
            'Data' => ['IsSuccessful' => true],
        ], JSON_THROW_ON_ERROR)));
        $this->detail();

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('S-NS', secure: false))->paid());
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-CAN', reference: 'VPO-1')->status);
        self::assertSame(Status::REFUNDED, $vpos->refund('S-REF', Money::of('50.00', Currency::TRY), 'VPO-1')->status);
        self::assertSame(Status::PAID, $vpos->query('S-Q')->status);
    }
}
