<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Msu;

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

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('payten', [
            'merchant' => 'MERCHANT1',
            'api' => ['username' => 'api@merchant.test', 'password' => 'PASS123'],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-MSU-1', bool $secure = true, bool $capture = true): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            redirect: 'https://site.test/odeme/donus',
            secure: $secure,
            capture: $capture,
        );
    }

    private function session(string $token = 'MSU-SESSION-TOKEN-123'): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'responseCode' => '00',
            'sessionToken' => $token,
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        return array_merge([
            'sessionToken' => (string) $pending->reference,
            'merchantPaymentId' => $pending->order,
            'amount' => $pending->amount->format(),
            'currency' => $pending->amount->currency->value,
            'mdStatus' => '1',
            'responseCode' => '00',
            'pgTranId' => 'PG-TRAN-1',
            'pgTranApprCode' => 'MSU01',
        ], $overrides);
    }

    protected function approval(): Result
    {
        $this->session('TOK-OK');
        $this->transport->reply(new Http\Response(200, json_encode([
            'responseCode' => '00',
            'transactionList' => [
                ['transactionStatus' => 'AP', 'pgTranId' => 'PG-TRAN-1', 'pgTranApprCode' => 'MSU01'],
            ],
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('PG-TRAN-1', $result->transaction);

        return $result;
    }

    protected function decline(): Result
    {
        $this->session('TOK-DEC');

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DEC'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, [
            'responseCode' => '99',
            'pgTranErrorCode' => '51',
            'pgTranErrorText' => 'Yetersiz bakiye',
        ]));
        self::assertSame(Code::FUNDS, $result->error?->code);

        return $result;
    }

    protected function rejection(): Result
    {
        $this->session('TOK-3D');

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3D'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, ['mdStatus' => '0']));
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function forgery(): Result
    {
        $this->session('TOK-SIG');

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SIG'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, ['sessionToken' => 'FORGED']));
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function tampering(): Result
    {
        $this->session('TOK-AMT');

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-AMT'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending, ['amount' => '1.00']));
        self::assertSame(1, $this->transport->count());

        return $result;
    }

    protected function duplicate(): array
    {
        $this->session('TOK-DUP');
        $this->transport->reply(new Http\Response(200, json_encode([
            'responseCode' => '00',
            'transactionList' => [['transactionStatus' => 'AP', 'pgTranId' => 'PG-1']],
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'responseCode' => '99',
            'errorCode' => 'ERR10030',
            'responseMsg' => 'Duplicate',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DUP'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);

        return [$vpos->complete($init->pending, $cb), $vpos->complete($init->pending, $cb)];
    }

    protected function timeout(): Result
    {
        $this->session('TOK-TO');
        $this->transport->fail(new Network('Timed out', timeout: true, sent: true));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TO'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function unmapped(): Result
    {
        $this->session('TOK-UNM');

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNM'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, [
            'responseCode' => '99',
            'errorCode' => 'ERR99999',
        ]));
    }

    protected function secrets(): array
    {
        $this->session('TOK-SEC');

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SEC'));
        self::assertNotNull($init->pending);

        return [
            'pending' => $init->pending->array(),
            'pan' => self::PAN,
            'cvv' => self::CVV,
        ];
    }

    public function testAllFourMsuProvidersAndManagementOps(): void
    {
        $providers = Vpos::providers();
        foreach (['payten', 'paratika', 'ziraatpay', 'vakifpays'] as $slug) {
            self::assertArrayHasKey($slug, $providers);
        }

        $ok = json_encode(['responseCode' => '00', 'pgTranId' => 'PG-1', 'transactionList' => [['transactionStatus' => 'AP', 'pgTranId' => 'PG-1']]], JSON_THROW_ON_ERROR);
        $this->transport
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok))
            ->reply(new Http\Response(200, $ok));

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('S-M1', secure: false, capture: false))->authorized());
        self::assertSame(Status::PAID, $vpos->query('S-M1')->status);
        self::assertTrue($vpos->capture('S-M1', Money::of('149.90', Currency::TRY), reference: 'PG-1')->paid());
        self::assertSame(Status::REFUNDED, $vpos->refund('S-M1', Money::of('50.00', Currency::TRY), reference: 'PG-1')->status);
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-M1', reference: 'PG-1')->status);
    }
}
