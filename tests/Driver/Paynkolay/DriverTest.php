<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Paynkolay;

use Vpos\Driver\Paynkolay\Signer;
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
    private const SX = 'SX_MERCHANT_123';
    private const SECRET = 'PAYNKOLAY_SECRET_456';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('paynkolay', [
            'sx' => self::SX,
            'secret' => ['key' => self::SECRET],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-PNK-1', bool $secure = true): Request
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
            'RESPONSE_CODE' => 2,
            'USE_3D' => 'true',
            'REFERENCE_CODE' => 'REF-PNK-999',
            'BANK_REQUEST_MESSAGE' => '<form>Paynkolay 3DS</form>',
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        $ref = $overrides['REFERENCE_CODE'] ?? ($pending->reference ?? 'REF-PNK-999');
        $order = $overrides['CLIENT_REFERENCE_CODE'] ?? $pending->order;
        $hash = Signer::hash([self::SX, $order, $ref, self::SECRET]);

        return array_merge([
            'CLIENT_REFERENCE_CODE' => $order,
            'REFERENCE_CODE' => $ref,
            'AMOUNT' => $pending->amount->format(),
            'MD_STATUS' => '1',
            'RESPONSE_CODE' => '2',
            'hashDatav2' => $hash,
        ], $overrides);
    }

    protected function approval(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'RESPONSE_CODE' => 2,
            'AUTH_CODE' => 'PNK001',
            'REFERENCE_CODE' => 'REF-PNK-999',
            'AMOUNT' => '149.90',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('PNK001', $result->auth);
        self::assertSame('REF-PNK-999', $result->transaction);

        return $result;
    }

    protected function decline(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'RESPONSE_CODE' => 0,
            'BANK_RESPONSE_CODE' => '51',
            'RESPONSE_DATA' => 'Yetersiz bakiye',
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

        return $vpos->complete($init->pending, $this->notification($init->pending, ['MD_STATUS' => '0']));
    }

    protected function forgery(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-FORGED'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, ['hashDatav2' => 'SAHTE=']));
    }

    protected function tampering(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TAMPER'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, ['AMOUNT' => '1.00']));
    }

    protected function duplicate(): array
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'RESPONSE_CODE' => 2,
            'AUTH_CODE' => 'PNK002',
            'REFERENCE_CODE' => 'REF-PNK-999',
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'RESPONSE_CODE' => 0,
            'RESPONSE_DATA' => 'İşlem zaten tamamlandı',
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
            'RESPONSE_CODE' => 0,
            'BANK_RESPONSE_CODE' => '888',
            'RESPONSE_DATA' => 'Bilinmeyen hata',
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

    public function testNon3DCancelAndRefund(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'RESPONSE_CODE' => 2,
            'USE_3D' => 'false',
            'AUTH_CODE' => 'NS-PNK',
            'REFERENCE_CODE' => 'REF-NS-1',
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['RESPONSE_CODE' => 2], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['RESPONSE_CODE' => 2], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('S-NS', secure: false))->paid());
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-CAN', reference: 'REF-NS-1')->status);
        self::assertSame(Status::REFUNDED, $vpos->refund('S-REF', Money::of('50.00', Currency::TRY), 'REF-NS-1')->status);
    }

    public function testInstallments(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'RESPONSE_CODE' => 2,
            'PAYMENT_BANK_LIST' => [
                ['INSTALLMENT' => 3, 'MERCHANT_COMMISSION_RATE' => '5.00'],
            ],
        ], JSON_THROW_ON_ERROR)));

        $list = $this->gateway()->installments('979200', Money::of('100.00', Currency::TRY));
        self::assertCount(1, $list);
        self::assertSame(3, $list[0]->count);
        self::assertSame(10500, $list[0]->total->amount);
    }

    public function testQuery(): void
    {
        $this->transport
            ->reply(new Http\Response(200, json_encode([
                'RESPONSE_CODE' => '2',
                'LIST' => [
                    [
                        'REFERENCE_CODE' => 'IKSIRPF1001',
                        'AUTH_CODE' => 'A100',
                        'STATUS' => 'SUCCESS',
                        'TRANSACTION_TYPE' => 'SALES',
                    ],
                ],
            ], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode([
                'RESPONSE_CODE' => '2',
                'LIST' => [
                    [
                        'REFERENCE_CODE' => 'IKSIRPF1002',
                        'STATUS' => 'NEW',
                        'TRANSACTION_TYPE' => 'SALES',
                    ],
                ],
            ], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode([
                'RESPONSE_CODE' => '2',
                'LIST' => [
                    [
                        'REFERENCE_CODE' => 'IKSIRPF1003',
                        'STATUS' => 'SUCCESS',
                        'TRANSACTION_TYPE' => 'CANCEL',
                    ],
                ],
            ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $paid = $vpos->query('S-Q1');
        self::assertSame(Status::PAID, $paid->status);
        self::assertSame('IKSIRPF1001', $paid->transaction);
        self::assertSame(Status::PENDING, $vpos->query('S-Q2')->status);
        self::assertSame(Status::CANCELLED, $vpos->query('S-Q3')->status);
    }
}
