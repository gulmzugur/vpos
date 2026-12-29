<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Iyzico;

use Vpos\Driver\Iyzico\Signer;
use Vpos\Enum\Code;
use Vpos\Enum\Currency;
use Vpos\Enum\Scheme;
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
    private const API = 'sandbox-api-key';
    private const SECRET = 'sandbox-secret-key';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('iyzico', [
            'api' => ['key' => self::API],
            'secret' => ['key' => self::SECRET],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-IYZ-1', bool $secure = true, bool $capture = true): Request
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
            email: 'test@example.com',
            name: 'Test Kullanıcı',
        );
    }

    private function initialize(string $payment = '100001'): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'success',
            'paymentId' => $payment,
            'threeDSHtmlContent' => base64_encode('<html><body>3DS</body></html>'),
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        $data = array_merge([
            'status' => 'success',
            'paymentId' => $pending->reference ?? '100001',
            'conversationId' => $pending->order,
            'conversationData' => '',
            'mdStatus' => '1',
        ], $overrides);

        $input = implode(':', [
            $data['conversationData'],
            $data['conversationId'],
            $data['mdStatus'],
            $data['paymentId'],
            $data['status'],
        ]);

        $data['signature'] = hash_hmac('sha256', $input, self::SECRET);

        return $data;
    }

    protected function approval(): Result
    {
        $this->initialize('100001');
        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'success',
            'conversationId' => 'S-OK',
            'paymentId' => '100001',
            'paidPrice' => '149.90',
            'currency' => 'TRY',
            'authCode' => 'AUTH01',
            'hostReference' => 'HOST01',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);
        self::assertSame('<html><body>3DS</body></html>', $init->action?->render());

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('100001', $result->transaction);
        self::assertSame('AUTH01', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->initialize('100002');
        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'failure',
            'errorCode' => '10051',
            'errorGroup' => 'NOT_SUFFICIENT_FUNDS',
            'errorMessage' => 'Kart limiti yetersiz',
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
        $this->initialize('100003');

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3D'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, [
            'mdStatus' => '0',
            'status' => 'failure',
        ]));

        // Yalnızca initialize isteği yapılmış olmalı, auth isteği yapılmamalı
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function forgery(): Result
    {
        $this->initialize('100004');

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SIG'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);
        $cb['signature'] = 'sahte-hmac-imza';

        $result = $vpos->complete($init->pending, $cb);
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function tampering(): Result
    {
        $this->initialize('100005');
        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'success',
            'conversationId' => 'S-AMT',
            'paymentId' => '100005',
            'paidPrice' => '1.00',
            'currency' => 'TRY',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-AMT'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function duplicate(): array
    {
        $this->initialize('100006');
        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'success',
            'conversationId' => 'S-DUP',
            'paymentId' => '100006',
            'paidPrice' => '149.90',
            'currency' => 'TRY',
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'failure',
            'errorCode' => '5146',
            'errorGroup' => 'INVALID_TRANSACTION',
            'errorMessage' => 'Ödeme zaten tamamlanmış',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DUP'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);
        $first = $vpos->complete($init->pending, $cb);
        $second = $vpos->complete($init->pending, $cb);

        return [$first, $second];
    }

    protected function timeout(): Result
    {
        $this->initialize('100007');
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
        $this->initialize('100008');
        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'failure',
            'errorCode' => '99999',
            'errorMessage' => 'Bilinmeyen iyzico hatası',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNM'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function secrets(): array
    {
        $this->initialize('100009');

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SEC'));
        self::assertNotNull($init->pending);

        return [
            'pending' => $init->pending->array(),
            'pan' => self::PAN,
            'cvv' => self::CVV,
        ];
    }

    public function testIyzwsV2AuthHeaderFixture(): void
    {
        $header = Signer::authorizationHeader('key1', 'sec1', '/payment/auth', '{"a":1}', 'RND1');
        $signature = hash_hmac('sha256', 'RND1/payment/auth{"a":1}', 'sec1');
        $expected = 'IYZWSv2 ' . base64_encode('apiKey:key1&randomKey:RND1&signature:' . $signature);

        self::assertSame($expected, $header);
    }

    public function testManagementOperationsAndBinLookup(): void
    {
        $this->transport
            ->reply(new Http\Response(200, json_encode(['status' => 'success', 'paymentStatus' => 'SUCCESS', 'paymentId' => 'P1'], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode(['status' => 'success', 'paymentId' => 'P1'], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode(['status' => 'success', 'paymentId' => 'P1'], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode(['status' => 'success', 'paymentId' => 'P1'], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode([
                'status' => 'success',
                'bankName' => 'İş Bankası',
                'bankCode' => '64',
                'cardFamily' => 'Maximum',
                'cardType' => 'CREDIT_CARD',
                'cardAssociation' => 'TROY',
                'commercial' => 0,
            ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();

        self::assertSame(Status::PAID, $vpos->query('S-1')->status);
        self::assertTrue($vpos->capture('S-1', Money::of('149.90', Currency::TRY), reference: 'P1')->paid());
        self::assertSame(Status::REFUNDED, $vpos->refund('S-1', Money::of('50.00', Currency::TRY), reference: 'P1')->status);
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-1', reference: 'P1')->status);

        $bin = $vpos->bin('979200');
        self::assertNotNull($bin);
        self::assertSame(Scheme::TROY, $bin->scheme);
        self::assertSame('Maximum', $bin->cardFamily);
    }

    public function testInstallments(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'success',
            'installmentDetails' => [
                [
                    'cardFamilyName' => 'Maximum',
                    'installmentPrices' => [
                        ['installmentNumber' => 1, 'totalPrice' => 100.00, 'installmentPrice' => 100.00],
                        ['installmentNumber' => 3, 'totalPrice' => 105.00, 'installmentPrice' => 35.00],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR)));

        $list = $this->gateway()->installments('979200', Money::of('100.00', Currency::TRY));
        self::assertCount(2, $list);
        self::assertSame(3, $list[1]->count);
        self::assertSame(10500, $list[1]->total->amount);
        self::assertSame('Maximum', $list[1]->program);
    }
}
