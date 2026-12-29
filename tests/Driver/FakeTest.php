<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver;

use Vpos\Driver\Fake;
use Vpos\Enum\Currency;
use Vpos\Payment\Card;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Payment\Result;
use Vpos\Tests\Contract\DriverCase;
use Vpos\Vpos;

final class FakeTest extends DriverCase
{
    private const PAN = '9792000000000001';
    private const CVV = '741';

    protected function gateway(): Vpos
    {
        return Vpos::fake();
    }

    private function payment(string $order = 'S-CONTRACT-1'): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            redirect: 'https://site.test/odeme/donus',
        );
    }

    protected function approval(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $callback = Fake::sign($init->pending);

        return $vpos->complete($init->pending, $callback);
    }

    protected function decline(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DEC'));
        self::assertNotNull($init->pending);

        $callback = Fake::sign($init->pending, ['code' => '51']);

        return $vpos->complete($init->pending, $callback);
    }

    protected function rejection(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3D'));
        self::assertNotNull($init->pending);

        $callback = Fake::sign($init->pending, ['authentication' => '0']);

        return $vpos->complete($init->pending, $callback);
    }

    protected function forgery(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SIG'));
        self::assertNotNull($init->pending);

        $callback = Fake::sign($init->pending);
        $callback['signature'] = 'forged-signature';

        return $vpos->complete($init->pending, $callback);
    }

    protected function tampering(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-AMT'));
        self::assertNotNull($init->pending);

        $callback = Fake::sign($init->pending, ['amount' => '100']);

        return $vpos->complete($init->pending, $callback);
    }

    protected function duplicate(): array
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DUP'));
        self::assertNotNull($init->pending);

        $callback = Fake::sign($init->pending);
        $first = $vpos->complete($init->pending, $callback);
        $second = $vpos->complete($init->pending, $callback);

        return [$first, $second];
    }

    protected function timeout(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TO'));
        self::assertNotNull($init->pending);

        $callback = Fake::sign($init->pending, ['code' => 'TIMEOUT']);

        return $vpos->complete($init->pending, $callback);
    }

    protected function unmapped(): Result
    {
        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNM'));
        self::assertNotNull($init->pending);

        $callback = Fake::sign($init->pending, ['code' => '9999']);

        return $vpos->complete($init->pending, $callback);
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
}
