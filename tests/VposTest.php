<?php

declare(strict_types=1);

namespace Vpos\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Vpos\Config\Field;
use Vpos\Config\Manifest;
use Vpos\Contract\Driver;
use Vpos\Contract\Transport;
use Vpos\Driver\Fake;
use Vpos\Enum\Capability;
use Vpos\Enum\Currency;
use Vpos\Enum\Status;
use Vpos\Failure\Config;
use Vpos\Failure\Unsupported;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;
use Vpos\Vpos;

final class VposTest extends TestCase
{
    protected function tearDown(): void
    {
        Vpos::reset();
    }

    public function testUnknownProviderThrowsConfigurationException(): void
    {
        $this->expectException(Config::class);
        Vpos::make('olmayan-banka', []);
    }

    public function testExtendValidatesManifestAndCurrencies(): void
    {
        Vpos::extend('custom-pos', Minimal::class);

        try {
            Vpos::make('custom-pos', []);
            self::fail('Eksik kimlik alanı Config fırlatmalıydı.');
        } catch (Config $e) {
            self::assertStringContainsString('merchantId', $e->getMessage());
        }

        $vpos = Vpos::make('custom-pos', ['merchantId' => 'M-1']);
        $paid = $vpos->pay(new Request('S-1', Money::of('10.00', Currency::TRY)));
        self::assertTrue($paid->paid());

        // Varsayılan manifest yalnızca TRY destekliyor
        try {
            $vpos->pay(new Request('S-2', Money::of('10.00', Currency::USD)));
            self::fail('Desteklenmeyen para birimi Config fırlatmalıydı.');
        } catch (Config $e) {
            self::assertStringContainsString('USD', $e->getMessage());
        }

        // Üye işyeri sözleşmesine göre para birimi listesi ayardan genişletilebilir
        $expanded = Vpos::make('custom-pos', [
            'merchantId' => 'M-1',
            'currencies' => [Currency::TRY, Currency::USD],
        ]);
        $usd = $expanded->pay(new Request('S-3', Money::of('10.00', Currency::USD)));
        self::assertTrue($usd->paid());
    }

    public function testUnsupportedCapabilityThrowsException(): void
    {
        Vpos::extend('custom-pos', Minimal::class);
        $vpos = Vpos::make('custom-pos', ['merchantId' => 'M-1']);

        $this->expectException(Unsupported::class);
        $vpos->query('S-1');
    }

    public function testPendingPaymentRoundTripSerialization(): void
    {
        $expires = new DateTimeImmutable('2026-12-30T12:00:00+00:00');
        $pending = new Pending(
            provider: 'isbank',
            order: 'S-1001',
            amount: Money::of('149.90', Currency::TRY),
            capture: false,
            reference: 'REF-1',
            expires: $expires,
            context: ['rnd' => 'abc123', 'installments' => 3],
        );

        $restored = Pending::from($pending->array());

        self::assertSame($pending->provider, $restored->provider);
        self::assertSame($pending->order, $restored->order);
        self::assertTrue($pending->amount->equals($restored->amount));
        self::assertFalse($restored->capture);
        self::assertSame('REF-1', $restored->reference);
        self::assertSame($expires->format(DateTimeImmutable::ATOM), $restored->expires?->format(DateTimeImmutable::ATOM));
        self::assertSame(['rnd' => 'abc123', 'installments' => 3], $restored->context);
    }

    #[Group('security')]
    public function testSharedDriverKeepsProviderIdentity(): void
    {
        Vpos::extend('first', Fake::class);
        Vpos::extend('second', Fake::class);
        $first = Vpos::make('first', [], sandbox: true);
        $second = Vpos::make('second', [], sandbox: true);
        $pending = $first->pay(new Request('ORDER', Money::of('10', Currency::TRY)))->pending;
        self::assertNotNull($pending);
        self::assertSame('first', $pending->provider);
        $callback = Fake::sign($pending);
        self::assertTrue($first->complete($pending, $callback)->paid());

        $this->expectException(Config::class);
        $second->complete($pending, $callback);
    }

    #[Group('security')]
    public function testChecksCurrencyWhenCompletingPayment(): void
    {
        Vpos::extend('local', Fake::class);
        $gateway = Vpos::make('local', ['currencies' => [Currency::TRY]], sandbox: true);
        $pending = new Pending('local', 'ORDER', Money::of('10', Currency::EUR));
        $this->expectException(Config::class);
        $gateway->complete($pending, Fake::sign($pending));
    }

    #[Group('security')]
    public function testCallbackMustBelongToSelectedProvider(): void
    {
        $pending = new Pending('isbank', 'ORDER', Money::of('50', Currency::TRY));
        $this->expectException(Config::class);
        Vpos::fake()->complete($pending, []);
    }

    #[Group('security')]
    public function testTransferMustBelongToSelectedProvider(): void
    {
        $pending = new Pending('havale', 'ORDER', Money::of('50', Currency::TRY));
        $this->expectException(Config::class);
        Vpos::fake()->confirm($pending, $pending->amount);
    }
}

final class Minimal implements Driver
{
    /**
     * @param array<string, mixed> $credentials
     * @param array<string, mixed> $definition
     */
    public function __construct(
        public readonly array $credentials,
        public readonly array $definition,
        public readonly bool $sandbox,
        public readonly Transport $transport,
        public readonly string $provider,
    ) {
    }

    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'custom-pos',
            fields: [new Field('merchantId', 'Üye İşyeri No', required: true)],
            capabilities: [Capability::NONSECURE],
            currencies: [Currency::TRY],
        );
    }

    public function pay(Request $request): Result
    {
        return new Result(
            status: Status::PAID,
            order: $request->order,
            amount: $request->amount,
        );
    }
}
