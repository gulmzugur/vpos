<?php

declare(strict_types=1);

namespace Vpos\Tests\Support;

use PHPUnit\Framework\TestCase;
use Vpos\Support\Iban;

final class IbanTest extends TestCase
{
    public function testIbanValidation(): void
    {
        // Standart IBAN mod-97 örnekleri
        self::assertTrue(Iban::valid('TR33 0006 1005 1978 6457 8413 26'));
        self::assertSame('TR330006100519786457841326', Iban::normalize('tr33 0006 1005 1978 6457 8413 26'));
        self::assertFalse(Iban::valid('TR330006100519786457841327')); // bozuk kontrol basamağı
        self::assertFalse(Iban::valid('TR3300061005197864578413')); // eksik uzunluk
        self::assertTrue(Iban::valid('DE89370400440532013000'));
    }
}
