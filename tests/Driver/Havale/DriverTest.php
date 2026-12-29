<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Havale;

use PHPUnit\Framework\TestCase;
use Vpos\Enum\Currency;
use Vpos\Enum\Status;
use Vpos\Failure\Config;
use Vpos\Failure\Unsupported;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Vpos;

final class DriverTest extends TestCase
{
    private const GARANTI = 'TR330006100519786457841326';
    private const ISBANK = 'TR320010009999901234567890';
    private const USD = 'TR330006100519786457841326';

    private function gateway(): Vpos
    {
        return Vpos::make('havale', [
            'accounts' => [
                [
                    'id' => 'garanti-try',
                    'bank' => 'Garanti BBVA',
                    'holder' => 'Firma A.Ş.',
                    'iban' => self::GARANTI,
                    'currency' => Currency::TRY,
                    'active' => true,
                ],
                [
                    'id' => 'isbank-try',
                    'bank' => 'İş Bankası',
                    'holder' => 'Firma A.Ş.',
                    'iban' => self::ISBANK,
                    'currency' => Currency::TRY,
                    'active' => true,
                    'instructions' => 'Özel İş Bankası talimatı: {amount} {currency} -> {iban} ({reference})',
                ],
                [
                    'id' => 'garanti-usd',
                    'bank' => 'Garanti BBVA',
                    'holder' => 'Firma A.Ş.',
                    'iban' => self::USD,
                    'currency' => Currency::USD,
                    'active' => true,
                ],
                [
                    'id' => 'pasif-eur',
                    'bank' => 'Garanti BBVA',
                    'holder' => 'Firma A.Ş.',
                    'iban' => self::GARANTI,
                    'currency' => Currency::EUR,
                    'active' => false,
                ],
            ],
            'instructions' => "{amount} {currency} tutarını gönderin.\n{bank} - {holder}: {iban}\nAçıklama: {reference}\nSon ödeme: {expires}",
            'ttl' => 'P3D',
        ]);
    }

    public function testPayGeneratesPendingInstructionsAndRepeatsAccountLinesWhenUnselected(): void
    {
        $vpos = $this->gateway();
        $result = $vpos->pay(new Request(
            order: 'HV-100',
            amount: Money::of('250.00', Currency::TRY),
        ));

        self::assertTrue($result->pending());
        self::assertNotNull($result->pending);
        self::assertNotNull($result->instructions);
        self::assertCount(2, $result->instructions->accounts);
        self::assertStringContainsString('250.00 TRY', $result->instructions->text);
        self::assertStringContainsString(self::GARANTI, $result->instructions->text);
        self::assertStringContainsString(self::ISBANK, $result->instructions->text);
        self::assertStringContainsString($result->instructions->reference, $result->instructions->text);
        self::assertNotNull($result->instructions->expires);
    }

    public function testSelectedAccountUsesPerAccountInstructions(): void
    {
        $vpos = $this->gateway();
        $result = $vpos->pay(new Request(
            order: 'HV-101',
            amount: Money::of('100.00', Currency::TRY),
            account: 'isbank-try',
        ));

        self::assertNotNull($result->instructions);
        self::assertCount(1, $result->instructions->accounts);
        self::assertSame('isbank-try', $result->instructions->accounts[0]->id);
        self::assertStringStartsWith('Özel İş Bankası talimatı:', $result->instructions->text);
        self::assertStringNotContainsString(self::GARANTI, $result->instructions->text);
    }

    public function testConfirmRequiresExactAmountAndCurrency(): void
    {
        $vpos = $this->gateway();
        $init = $vpos->pay(new Request(
            order: 'HV-102',
            amount: Money::of('149.90', Currency::TRY),
        ));
        self::assertNotNull($init->pending);

        $short = $vpos->confirm($init->pending, Money::of('149.89', Currency::TRY));
        self::assertSame(Status::PENDING, $short->status);
        self::assertFalse($short->paid());

        $over = $vpos->confirm($init->pending, Money::of('150.00', Currency::TRY));
        self::assertSame(Status::PENDING, $over->status);

        $currency = $vpos->confirm($init->pending, Money::of('149.90', Currency::USD));
        self::assertSame(Status::PENDING, $currency->status);

        $exact = $vpos->confirm($init->pending, Money::of('149.90', Currency::TRY));
        self::assertTrue($exact->paid());
        self::assertSame(Status::PAID, $exact->status);
    }

    public function testNoActiveAccountForCurrencyThrows(): void
    {
        $this->expectException(Config::class);

        $this->gateway()->pay(new Request(
            order: 'HV-103',
            amount: Money::of('50.00', Currency::EUR),
        ));
    }

    public function testInstructionsMustContainReferencePlaceholder(): void
    {
        $this->expectException(Config::class);

        Vpos::make('havale', [
            'accounts' => [
                [
                    'id' => 'g1',
                    'bank' => 'Garanti BBVA',
                    'holder' => 'Firma A.Ş.',
                    'iban' => self::GARANTI,
                    'currency' => Currency::TRY,
                ],
            ],
            'instructions' => 'Tutar: {amount} {currency}',
        ]);
    }

    public function testInvalidIbanIsRejected(): void
    {
        $this->expectException(Config::class);

        Vpos::make('havale', [
            'accounts' => [
                [
                    'id' => 'g1',
                    'bank' => 'Garanti BBVA',
                    'holder' => 'Firma A.Ş.',
                    'iban' => 'TR000006100519786457841326',
                    'currency' => Currency::TRY,
                ],
            ],
            'instructions' => 'Ref: {reference}',
        ]);
    }

    public function testNoActiveAccountsAtAllIsRejected(): void
    {
        $this->expectException(Config::class);

        Vpos::make('havale', [
            'accounts' => [
                [
                    'id' => 'g1',
                    'bank' => 'Garanti BBVA',
                    'holder' => 'Firma A.Ş.',
                    'iban' => self::GARANTI,
                    'currency' => Currency::TRY,
                    'active' => false,
                ],
            ],
            'instructions' => 'Ref: {reference}',
        ]);
    }

    public function testHtmlOutputEscapesSpecialCharacters(): void
    {
        $vpos = Vpos::make('havale', [
            'accounts' => [
                [
                    'id' => 'g1',
                    'bank' => 'Garanti <script>',
                    'holder' => 'Firma & Co',
                    'iban' => self::GARANTI,
                    'currency' => Currency::TRY,
                ],
            ],
            'instructions' => '{bank} / {holder} / {reference}',
        ]);

        $res = $vpos->pay(new Request('HV-XSS', Money::of('10.00', Currency::TRY)));
        self::assertNotNull($res->instructions);
        self::assertStringNotContainsString('<script>', $res->instructions->html());
        self::assertStringContainsString('&lt;script&gt;', $res->instructions->html());
    }

    public function testCompleteAndQueryAreUnsupported(): void
    {
        $vpos = $this->gateway();
        $init = $vpos->pay(new Request('HV-UNSUP', Money::of('10.00', Currency::TRY)));
        self::assertNotNull($init->pending);

        $this->expectException(Unsupported::class);
        $vpos->query('HV-UNSUP');
    }
}
