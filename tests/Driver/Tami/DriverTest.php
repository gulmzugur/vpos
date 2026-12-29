<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Tami;

use Vpos\Driver\Tami\Signer;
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
    private const KID = 'KID-TEST-1';
    private const KEY = 'VEVTVF9KVVdfU0VDUkVUX0tFWV8xMjM0NTY3ODkw';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('tami', [
            'merchant' => ['number' => '100001'],
            'terminal' => ['number' => '200002'],
            'secret' => ['key' => 'TAMI_SECRET_KEY'],
            'signing' => ['id' => self::KID, 'key' => self::KEY],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-TAMI-1', bool $secure = true): Request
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
            'success' => true,
            'threeDSHtmlContent' => base64_encode('<form>Tami 3DS</form>'),
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        $sig = Signer::jwkSignature(['orderId' => $pending->order], self::KID, self::KEY);

        return array_merge([
            'orderId' => $pending->order,
            'success' => 'true',
            'securityHash' => $sig,
        ], $overrides);
    }

    protected function approval(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'success' => true,
            'orderId' => 'S-OK',
            'amount' => '149.90',
            'bankReferenceNumber' => 'TAMI-BRN-1',
            'authCode' => 'TM001',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);
        self::assertSame('<form>Tami 3DS</form>', $init->action?->html);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('TAMI-BRN-1', $result->transaction);
        self::assertSame('TM001', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'success' => false,
            'errorCode' => '51',
            'errorMessage' => 'Yetersiz bakiye',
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
            'success' => 'false',
            'errorMessage' => '3D doğrulama başarısız',
        ]));
    }

    protected function forgery(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-FORGED'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, [
            'securityHash' => 'a.b.SAHTE_IMZA',
        ]));
    }

    protected function tampering(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'success' => true,
            'orderId' => 'S-TAMPER',
            'amount' => '1.00',
            'bankReferenceNumber' => 'TAMI-T',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TAMPER'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function duplicate(): array
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'success' => true,
            'orderId' => 'S-DUP',
            'amount' => '149.90',
            'bankReferenceNumber' => 'TAMI-DUP',
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'success' => false,
            'errorCode' => '05',
            'errorMessage' => 'Tekrar eden işlem',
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
            'success' => false,
            'errorCode' => '888',
            'errorMessage' => 'Bilinmeyen hata',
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
            'success' => true,
            'bankReferenceNumber' => 'TAMI-NS-1',
            'authCode' => 'NS-TM',
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['success' => true], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['success' => true], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('S-NS', secure: false))->paid());
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-CAN')->status);
        self::assertSame(Status::REFUNDED, $vpos->refund('S-REF', Money::of('50.00', Currency::TRY))->status);
    }

    public function testInstallments(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'success' => true,
            'isInstallment' => true,
            'cardBrand' => 'Bonus',
            'installments' => [2, 3, 6],
        ], JSON_THROW_ON_ERROR)));

        $list = $this->gateway()->installments('979200', Money::of('120.00', Currency::TRY));
        self::assertCount(3, $list);
        self::assertSame(6, $list[2]->count);
        self::assertSame(2000, $list[2]->each->amount);
    }

    public function testQuery(): void
    {
        $sign = static function (array $body, string $aud = '100001:200002', string $k = self::KEY): string {
            $header = Signer::base64UrlEncode(json_encode(['alg' => 'HS512', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
            $payload = Signer::base64UrlEncode(json_encode([
                'iss' => 'tami',
                'aud' => $aud,
                'tami:body' => $body,
                'tami:apiVersion' => 'v4',
            ], JSON_THROW_ON_ERROR));
            $key = base64_decode(strtr($k, '-_', '+/'), true) ?: $k;
            $sig = Signer::base64UrlEncode(hash_hmac('sha512', $header . '.' . $payload, $key, true));

            return $header . '.' . $payload . '.' . $sig;
        };

        $this->transport
            ->reply(new Http\Response(200, json_encode([
                'signedResponse' => $sign([
                    'success' => true,
                    'content' => [[
                        'orderId' => 'S-Q1',
                        'orderStatus' => 'AUTH',
                        'paymentStatus' => 'SUCCESS',
                        'transactions' => [[
                            'bankAuthCode' => 'TAMI-A1',
                            'bankReferenceNumber' => 'TAMI-R1',
                        ]],
                    ]],
                ]),
            ], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode([
                'signedResponse' => $sign([
                    'success' => true,
                    'content' => [[
                        'orderId' => 'S-Q2',
                        'orderStatus' => 'PARTIAL_REFUND',
                        'paymentStatus' => 'SUCCESS',
                    ]],
                ]),
            ], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode([
                'signedResponse' => $sign([
                    'success' => true,
                    'content' => [[
                        'orderId' => 'S-Q3',
                        'orderStatus' => 'AUTH',
                        'paymentStatus' => 'NOT_COMPLETED',
                    ]],
                ]),
            ], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode([
                'signedResponse' => $sign([
                    'success' => true,
                    'content' => [],
                ], aud: '999999:888888'),
            ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $paid = $vpos->query('S-Q1');
        self::assertSame(Status::PAID, $paid->status);
        self::assertSame('TAMI-R1', $paid->transaction);
        self::assertSame('TAMI-A1', $paid->auth);
        self::assertSame(Status::PARTIAL, $vpos->query('S-Q2')->status);
        self::assertSame(Status::PENDING, $vpos->query('S-Q3')->status);

        $forged = $vpos->query('S-Q4');
        self::assertSame(Status::FAILED, $forged->status);
        self::assertSame(\Vpos\Enum\Code::SIGNATURE, $forged->error?->code);
    }
}
