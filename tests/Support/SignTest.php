<?php

declare(strict_types=1);

namespace Vpos\Tests\Support;

use PHPUnit\Framework\TestCase;
use Vpos\Support\Sign;

final class SignTest extends TestCase
{
    public function testSignatureConstantTimeComparison(): void
    {
        self::assertTrue(Sign::equals('abc123', 'abc123'));
        self::assertFalse(Sign::equals('abc123', 'abc124'));
        self::assertFalse(Sign::equals('', ''));
    }
}
