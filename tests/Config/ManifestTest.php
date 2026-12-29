<?php

declare(strict_types=1);

namespace Vpos\Tests\Config;

use PHPUnit\Framework\TestCase;
use Vpos\Config\Field;
use Vpos\Config\Manifest;
use Vpos\Enum\Capability;
use Vpos\Enum\Currency;
use Vpos\Failure\Config;

final class ManifestTest extends TestCase
{
    public function testManifestValidationAndCapabilities(): void
    {
        $manifest = new Manifest(
            driver: 'demo',
            fields: [
                new Field('key', 'Anahtar', required: true, secret: true),
                new Field('note', 'Not', required: false),
            ],
            capabilities: [Capability::THREEDS, Capability::QUERY],
            currencies: [Currency::TRY, Currency::EUR],
        );

        self::assertTrue($manifest->supports(Capability::QUERY));
        self::assertFalse($manifest->supports(Capability::WEBHOOK));
        self::assertTrue($manifest->accepts(Currency::TRY));
        self::assertFalse($manifest->accepts(Currency::USD));

        $manifest->validate(['key' => 'secret']);

        $this->expectException(Config::class);
        $manifest->validate(['key' => '   ']);
    }
}
