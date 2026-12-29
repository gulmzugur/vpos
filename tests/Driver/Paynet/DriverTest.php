<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Paynet;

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
        return Vpos::make('paynet', [
            'secret' => ['key' => 'sck_test_paynet_12345'],
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-PYN-1', bool $secure = true): Request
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
            'code' => 0,
            'session_id' => 'SESS-PYN-999',
            'html_content' => '<form>Paynet 3DS</form>',
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        return array_merge([
            'session_id' => $pending->reference ?? 'SESS-PYN-999',
            'token_id' => 'TOK-PYN-999',
            'md_status' => '1',
        ], $overrides);
    }

    protected function approval(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'is_succeed' => true,
            'reference_no' => 'S-OK',
            'amount' => '149,90',
            'xact_id' => 'XACT-100',
            'authorization_code' => 'PYN001',
        ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('XACT-100', $result->transaction);
        self::assertSame('PYN001', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'is_succeed' => false,
            'reference_no' => 'S-DEC',
            'bank_error_code' => '51',
            'paynet_error_message' => 'Yetersiz bakiye',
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

        return $vpos->complete($init->pending, $this->notification($init->pending, ['md_status' => '0']));
    }

    protected function forgery(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-FORGED'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, ['session_id' => 'SAHTE-SESS']));
    }

    protected function tampering(): Result
    {
        $this->initialize();
        $this->transport->reply(new Http\Response(200, json_encode([
            'is_succeed' => true,
            'reference_no' => 'S-TAMPER',
            'amount' => '1,00',
            'xact_id' => 'XACT-T',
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
            'is_succeed' => true,
            'reference_no' => 'S-DUP',
            'amount' => '149,90',
            'xact_id' => 'XACT-DUP',
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode([
            'is_succeed' => false,
            'paynet_error_id' => '1',
            'paynet_error_message' => 'Oturum zaten kullanıldı',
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
            'is_succeed' => false,
            'reference_no' => 'S-UNMAP',
            'bank_error_code' => '888',
            'paynet_error_message' => 'Bilinmeyen hata',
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
            'is_succeed' => true,
            'xact_id' => 'XACT-NS-1',
            'authorization_code' => 'NS-PYN',
        ], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['code' => 0], JSON_THROW_ON_ERROR)));
        $this->transport->reply(new Http\Response(200, json_encode(['code' => 100], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('S-NS', secure: false))->paid());
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-CAN', reference: 'XACT-NS-1')->status);
        self::assertSame(Status::REFUNDED, $vpos->refund('S-REF', Money::of('50.00', Currency::TRY), 'XACT-NS-1')->status);
    }

    public function testInstallments(): void
    {
        $this->transport->reply(new Http\Response(200, json_encode([
            'code' => 0,
            'data' => [
                [
                    'bank_name' => 'Bonus',
                    'ratio' => [
                        ['instalment' => 3, 'total_amount' => '106.00'],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR)));

        $list = $this->gateway()->installments('979200', Money::of('100.00', Currency::TRY));
        self::assertCount(1, $list);
        self::assertSame(3, $list[0]->count);
        self::assertSame(10600, $list[0]->total->amount);
    }

    public function testQuery(): void
    {
        $this->transport
            ->reply(new Http\Response(200, json_encode([
                'code' => 0,
                'Data' => [
                    [
                        'xact_id' => 'XACT-Q1',
                        'authorization_code' => 'AUTH-Q1',
                        'reference_code' => 'REF-Q1',
                        'transaction_type' => 1,
                        'is_succeed' => true,
                        'reversed' => false,
                        'amount' => '150.00',
                        'reversal_remain_amount' => '150.00',
                    ],
                ],
            ], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode([
                'code' => 0,
                'Data' => [
                    [
                        'xact_id' => 'XACT-Q2',
                        'transaction_type' => 1,
                        'is_succeed' => true,
                        'reversed' => false,
                        'amount' => '150.00',
                        'reversal_remain_amount' => '100.00',
                    ],
                ],
            ], JSON_THROW_ON_ERROR)))
            ->reply(new Http\Response(200, json_encode([
                'code' => 0,
                'Data' => [
                    [
                        'xact_id' => 'XACT-Q3',
                        'transaction_type' => 1,
                        'is_succeed' => true,
                        'reversed' => true,
                    ],
                ],
            ], JSON_THROW_ON_ERROR)));

        $vpos = $this->gateway();
        $paid = $vpos->query('S-Q1');
        self::assertSame(Status::PAID, $paid->status);
        self::assertSame('XACT-Q1', $paid->transaction);
        self::assertSame(Status::PARTIAL, $vpos->query('S-Q2')->status);
        self::assertSame(Status::CANCELLED, $vpos->query('S-Q3')->status);
    }
}
