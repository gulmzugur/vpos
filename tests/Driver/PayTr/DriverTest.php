<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\PayTr;

use PHPUnit\Framework\Attributes\Group;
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
use Vpos\Support\Sign;
use Vpos\Tests\Contract\DriverCase;
use Vpos\Tests\Support\Transport;
use Vpos\Vpos;

final class DriverTest extends DriverCase
{
    private const PAN = '9792000000000001';
    private const CVV = '123';
    private const MERCHANT = '100001';
    private const KEY = 'PAYTR_KEY_TEST_123';
    private const SALT = 'PAYTR_SALT_TEST_456';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('paytr', [
            'merchant' => ['id' => self::MERCHANT, 'key' => self::KEY, 'salt' => self::SALT],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-PAYTR-1', bool $secure = true, bool $hosted = false): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: $hosted ? null : new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            redirect: 'https://site.test/odeme/donus',
            secure: $secure,
            hosted: $hosted,
            email: 'test@site.test',
        );
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, string $status = 'success', array $overrides = []): array
    {
        $order = $overrides['merchant_oid'] ?? $pending->order;
        $total = $overrides['total_amount'] ?? (string) $pending->amount->amount;
        $outcome = $overrides['status'] ?? $status;

        $hash = Sign::hmacSha256Base64(
            $order . self::SALT . $outcome . $total,
            self::KEY,
        );

        return array_merge([
            'merchant_oid' => $order,
            'status' => $outcome,
            'total_amount' => $total,
            'currency' => 'TL',
            'hash' => $hash,
        ], $overrides);
    }

    protected function approval(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);
        self::assertNotNull($init->action);
        self::assertSame('POST', $init->action->method);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function decline(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DEC'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, 'failed', [
            'failed_reason_code' => '1',
            'failed_reason_msg' => 'Yetersiz bakiye',
        ]));
    }

    protected function rejection(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3DF'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, 'failed', [
            'failed_reason_code' => '2',
            'failed_reason_msg' => '3D doğrulama başarısız',
        ]));
    }

    protected function forgery(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-FORGED'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);
        $cb['hash'] = 'SAHTE_HASH_DEGERI=';

        return $vpos->complete($init->pending, $cb);
    }

    protected function tampering(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TAMPER'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, 'success', [
            'total_amount' => '100',
        ]));
    }

    protected function duplicate(): array
    {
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
        $this->transport->fail(new Network('Zaman aşımı', timeout: true, sent: true));

        $vpos = $this->gateway();
        $result = $vpos->pay($this->payment('S-TO', secure: false));
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function unmapped(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNMAP'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, 'failed', [
            'failed_reason_code' => '999',
            'failed_reason_msg' => 'Bilinmeyen PayTR kodu',
        ]));
    }

    protected function secrets(): array
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SEC'));
        self::assertNotNull($init->pending);

        return [
            'pending' => $init->pending->array(),
            'pan' => self::PAN,
            'cvv' => self::CVV,
        ];
    }

    public function testIframeHostedFlow(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'success',
            'token' => 'IFRAME-TOKEN-XYZ',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-IFRAME', secure: true, hosted: true));

        self::assertTrue($init->redirect());
        self::assertNotNull($init->action);
        self::assertSame('GET', $init->action->method);
        self::assertSame('https://www.paytr.com/odeme/guvenli/IFRAME-TOKEN-XYZ', $init->action->url);
    }

    public function testNon3DPayment(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'success',
        ], JSON_THROW_ON_ERROR)));

        $result = $this->gateway()->pay($this->payment('S-N3D', secure: false));

        self::assertTrue($result->paid());
    }

    #[Group('security')]
    public function testWebhookVerificationAndHandling(): void
    {
        $vpos = $this->gateway();
        $hash = Sign::hmacSha256Base64('S-WH-1' . self::SALT . 'success' . '14990', self::KEY);
        $payload = http_build_query([
            'merchant_oid' => 'S-WH-1',
            'status' => 'success',
            'total_amount' => '14990',
            'hash' => $hash,
        ]);

        $ok = $vpos->webhook($payload, []);
        self::assertTrue($ok->paid());
        self::assertSame('S-WH-1', $ok->order);

        $bad = $vpos->webhook($payload . '&hash=WRONG', []);
        self::assertTrue($bad->failed());
        self::assertSame(Code::SIGNATURE, $bad->error?->code);
    }

    public function testQueryAndRefund(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'success',
            'payment_amount' => '149.90',
        ], JSON_THROW_ON_ERROR)));

        $this->transport->reply(new Http\Response(200, json_encode([
            'status' => 'success',
            'is_test' => 1,
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        self::assertSame(Status::PAID, $vpos->query('S-Q-1')->status);
        self::assertSame(Status::REFUNDED, $vpos->refund('S-Q-1', Money::of('50.00', Currency::TRY))->status);
    }
}
