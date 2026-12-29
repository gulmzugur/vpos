<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Craftgate;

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
use Vpos\Support\Sign;
use Vpos\Tests\Contract\DriverCase;
use Vpos\Tests\Support\Transport;
use Vpos\Vpos;

final class DriverTest extends DriverCase
{
    private const PAN = '9792000000000001';
    private const CVV = '741';
    private const WEBHOOK = 'CG_HOOK_SECRET_999';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('craftgate', [
            'api' => ['key' => 'sandbox-api-key'],
            'secret' => ['key' => 'sandbox-secret-key'],
            'webhook' => ['key' => self::WEBHOOK],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-CG-1', bool $secure = true, bool $hosted = false): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: $hosted ? null : new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            redirect: 'https://site.test/odeme/donus',
            secure: $secure,
            hosted: $hosted,
        );
    }

    private function initialize(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'data' => [
                'paymentId' => 55501,
                'htmlContent' => base64_encode('<form>Craftgate 3DS</form>'),
            ],
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        return array_merge([
            'paymentId' => $pending->reference ?? '55501',
            'conversationId' => $pending->order,
            'status' => 'SUCCESS',
            'mdStatus' => '1',
        ], $overrides);
    }

    protected function approval(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'data' => [
                'id' => 55501,
                'conversationId' => 'S-OK',
                'paidPrice' => 149.90,
                'currency' => 'TRY',
                'paymentStatus' => 'SUCCESS',
                'authCode' => 'CG001',
            ],
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);
        self::assertSame('<form>Craftgate 3DS</form>', $init->action?->html);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('55501', $result->transaction);
        self::assertSame('CG001', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(422, json_encode([
            'errors' => [
                'errorCode' => '10051',
                'errorDescription' => 'Yetersiz bakiye',
            ],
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
            'status' => 'FAILURE',
            'mdStatus' => '0',
        ]));
    }

    protected function forgery(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-FORGED'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, [
            'paymentId' => '99999',
        ]));
    }

    protected function tampering(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'data' => [
                'id' => 55501,
                'conversationId' => 'S-TAMPER',
                'paidPrice' => 1.00,
                'currency' => 'TRY',
                'paymentStatus' => 'SUCCESS',
            ],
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
            'data' => [
                'id' => 55501,
                'conversationId' => 'S-DUP',
                'paidPrice' => 149.90,
                'currency' => 'TRY',
                'paymentStatus' => 'SUCCESS',
            ],
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(422, json_encode([
            'errors' => [
                'errorCode' => '10005',
                'errorDescription' => 'Ödeme zaten tamamlandı',
            ],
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
        $this->transport->reply(new Http\Response(422, json_encode([
            'errors' => [
                'errorCode' => '99887',
                'errorDescription' => 'Bilinmeyen Craftgate hatası',
            ],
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

    public function testCheckoutHostedBinWebhookCaptureCancelRefundAndQuery(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'data' => [
                'token' => 'CHK-TOK-1',
                'pageUrl' => 'https://sandbox-checkout.craftgate.io/CHK-TOK-1',
            ],
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'data' => [
                'id' => 77701,
                'conversationId' => 'S-HOST',
                'paidPrice' => 149.90,
                'currency' => 'TRY',
                'paymentStatus' => 'SUCCESS',
            ],
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'data' => [
                'binNumber' => '979200',
                'cardAssociation' => 'TROY',
                'bankName' => 'Ziraat Bankası',
                'bankCode' => 10,
                'cardType' => 'CREDIT_CARD',
                'commercial' => false,
            ],
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['data' => ['id' => 77701, 'paymentStatus' => 'SUCCESS']], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['data' => ['status' => 'SUCCESS']], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['data' => ['status' => 'SUCCESS']], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['data' => ['id' => 77701, 'paymentStatus' => 'SUCCESS']], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-HOST', secure: true, hosted: true));
        self::assertSame('GET', $init->action?->method);
        self::assertNotNull($init->pending);
        self::assertTrue($vpos->complete($init->pending, ['token' => 'CHK-TOK-1'])->paid());

        $bin = $vpos->bin('979200');
        self::assertNotNull($bin);
        self::assertSame(Scheme::TROY, $bin->scheme);
        self::assertSame('Ziraat Bankası', $bin->bankName);

        self::assertSame(Status::PAID, $vpos->capture('S-CAP', Money::of('149.90', Currency::TRY), '77701')->status);
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-CAN', reference: '77701')->status);
        self::assertSame(Status::REFUNDED, $vpos->refund('S-REF', Money::of('50.00', Currency::TRY), '77701')->status);
        self::assertSame(Status::PAID, $vpos->query('77701')->status);

        $payload = json_encode([
            'eventType' => 'API_AUTH',
            'eventTimestamp' => '1700000000',
            'status' => 'SUCCESS',
            'payloadId' => '77701',
        ], JSON_THROW_ON_ERROR);
        $signature = Sign::hmacSha256Base64('API_AUTH1700000000SUCCESS77701', self::WEBHOOK);
        self::assertTrue($vpos->webhook($payload, ['x-cg-signature-v1' => $signature])->paid());
        self::assertSame(Code::SIGNATURE, $vpos->webhook($payload, ['x-cg-signature-v1' => 'BAD'])->error?->code);
    }

    public function testInstallmentsCardStorageRecurringAndPaymentLink(): void
    {
        // 1) installments
        $this->transport->reply(new Http\Response(200, json_encode([
            'data' => [
                'items' => [
                    [
                        'cardFamilyName' => 'Bonus',
                        'installmentPrices' => [
                            ['installmentNumber' => 1, 'totalPrice' => 100.00, 'installmentPrice' => 100.00],
                            ['installmentNumber' => 3, 'totalPrice' => 105.00, 'installmentPrice' => 35.00],
                        ],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR)));

        // 2) storeCard
        $this->transport->reply(new Http\Response(200, json_encode([
            'data' => [
                'cardToken' => 'TOK-CARD-1',
                'cardUserKey' => 'USER-KEY-1',
                'binNumber' => '979200',
                'lastFourDigits' => '0001',
                'cardAlias' => 'Test Kullanıcı',
            ],
        ], JSON_THROW_ON_ERROR)));

        // 3) chargeRecurring
        $this->transport->reply(new Http\Response(200, json_encode([
            'data' => [
                'id' => 88801,
                'paymentStatus' => 'SUCCESS',
                'authCode' => 'REC01',
            ],
        ], JSON_THROW_ON_ERROR)));

        // 4) deleteCard
        $this->transport->reply(new Http\Response(200, json_encode(['data' => []], JSON_THROW_ON_ERROR)));

        // 5) createLink
        $this->transport->reply(new Http\Response(200, json_encode([
            'data' => [
                'id' => 99901,
                'token' => 'LNK-TOK-1',
                'url' => 'https://sandbox-link.craftgate.io/LNK-TOK-1',
            ],
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();

        $inst = $vpos->installments('979200', Money::of('100.00', Currency::TRY));
        self::assertCount(2, $inst);
        self::assertSame(3, $inst[1]->count);
        self::assertSame(10500, $inst[1]->total->amount);
        self::assertSame('Bonus', $inst[1]->program);

        $stored = $vpos->store(new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'), 'USER-KEY-1');
        self::assertSame('TOK-CARD-1', $stored->token);
        self::assertSame('USER-KEY-1', $stored->customer);

        $rec = $vpos->recur(new Request(
            order: 'S-REC-1',
            amount: Money::of('49.90', Currency::TRY),
            token: $stored->token,
            meta: ['cardUserKey' => $stored->customer],
        ));
        self::assertTrue($rec->paid());
        self::assertSame('REC01', $rec->auth);

        self::assertTrue($vpos->forget($stored->token, $stored->customer));

        $link = $vpos->link(new Request(
            order: 'S-LINK-1',
            amount: Money::of('149.90', Currency::TRY),
            description: 'Danışmanlık Paketi',
        ));
        self::assertTrue($link->redirect());
        self::assertSame('https://sandbox-link.craftgate.io/LNK-TOK-1', $link->action?->url);
    }
}
