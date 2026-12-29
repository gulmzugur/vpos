<?php

declare(strict_types=1);

namespace Vpos\Tests\Payment;

use PHPUnit\Framework\TestCase;
use Vpos\Enum\Code;
use Vpos\Payment\Error;

final class ErrorTest extends TestCase
{
    public function testDefaultsAndOverrides(): void
    {
        $default = new Error(Code::FUNDS, remote: '51', detail: 'Insufficient');
        self::assertSame(Code::FUNDS->message(), $default->message);
        self::assertTrue($default->retry);
        self::assertSame('51', $default->remote);
        self::assertSame('Insufficient', $default->detail);

        $permanent = new Error(Code::SIGNATURE);
        self::assertFalse($permanent->retry);

        $custom = new Error(Code::UNMAPPED, message: 'Özel mesaj', retry: true);
        self::assertSame('Özel mesaj', $custom->message);
        self::assertTrue($custom->retry);

        foreach (Code::cases() as $code) {
            self::assertNotSame('', $code->message());
        }
    }
}
