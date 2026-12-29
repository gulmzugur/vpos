<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Tosla;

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
    private const CVV = '741';
    private const CLIENT = '1000000494';
    private const USER = 'POS_ENT_Test_001';
    private const PASSWORD = 'TOSLA_SECRET_PASS';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('tosla', [
            'client' => ['id' => self::CLIENT],
            'api' => ['user' => self::USER, 'password' => self::PASSWORD],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-TOSLA-1', bool $secure = true, bool $hosted = false): Request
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

    private function session(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'Code' => 0,
            'Message' => 'Basarili',
            'ThreeDSessionId' => 'TOSLA-SESSION-999',
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        $base = array_merge([
            'OrderId' => $pending->order,
            'Amount' => (string) $pending->amount->amount,
            'MdStatus' => '1',
            'BankResponseCode' => '00',
            'Code' => '0',
            'HostReferenceNumber' => 'HRN-100',
            'AuthCode' => 'TSL001',
            'HashParameters' => 'ClientId,ApiUser,OrderId,MdStatus,BankResponseCode',
        ], $overrides);

        $input = self::PASSWORD
            . self::CLIENT
            . self::USER
            . $base['OrderId']
            . $base['MdStatus']
            . $base['BankResponseCode'];

        $base['Hash'] = Sign::sha512Base64($input);

        return $base;
    }

    protected function approval(): Result
    {
        $this->session();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);
        self::assertNotNull($init->action);
        self::assertSame('POST', $init->action->method);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('HRN-100', $result->transaction);
        self::assertSame('TSL001', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->session();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DEC'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, [
            'BankResponseCode' => '51',
            'BankResponseMessage' => 'Yetersiz bakiye',
        ]));
    }

    protected function rejection(): Result
    {
        $this->session();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3DF'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, [
            'MdStatus' => '0',
            'BankResponseCode' => '',
        ]));
    }

    protected function forgery(): Result
    {
        $this->session();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-FORGED'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);
        $cb['Hash'] = 'SAHTE_HASH=';

        return $vpos->complete($init->pending, $cb);
    }

    protected function tampering(): Result
    {
        $this->session();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TAMPER'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, [
            'Amount' => '100',
        ]));
    }

    protected function duplicate(): array
    {
        $this->session();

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
        $this->session();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNMAP'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, [
            'BankResponseCode' => '888',
            'BankResponseMessage' => 'Bilinmeyen kod',
        ]));
    }

    protected function secrets(): array
    {
        $this->session();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SEC'));
        self::assertNotNull($init->pending);

        return [
            'pending' => $init->pending->array(),
            'pan' => self::PAN,
            'cvv' => self::CVV,
        ];
    }

    public function testHostedNon3DCaptureCancelRefundAndQuery(): void
    {
        $this->session();
        $this->transport->reply(new Http\Response(200, json_encode(['Code' => 0, 'BankResponseCode' => '00', 'AuthCode' => 'NS1'], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['Code' => 0], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['Code' => 0], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['Code' => 0], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['Code' => 0, 'BankResponseCode' => '00'], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $hosted = $vpos->pay($this->payment('S-HOST', secure: true, hosted: true));
        self::assertSame('GET', $hosted->action?->method);
        self::assertSame('https://prepentegrasyon.tosla.com/api/Payment/threeDSecure/TOSLA-SESSION-999', $hosted->action->url);

        self::assertTrue($vpos->pay($this->payment('S-NS', secure: false))->paid());
        self::assertSame(Status::PAID, $vpos->capture('S-CAP', Money::of('149.90', Currency::TRY))->status);
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-CAN')->status);
        self::assertSame(Status::REFUNDED, $vpos->refund('S-REF', Money::of('50.00', Currency::TRY))->status);
        self::assertSame(Status::PAID, $vpos->query('S-Q')->status);
    }
}
