<?php

declare(strict_types=1);

namespace Vpos\Tests\Failure;

use PHPUnit\Framework\TestCase;
use Vpos\Failure\Transport as Network;

final class TransportTest extends TestCase
{
    public function testTransportFlags(): void
    {
        $error = new Network('Timed out', timeout: true, sent: true, code: 28);
        self::assertTrue($error->timeout);
        self::assertTrue($error->sent);
        self::assertSame(28, $error->getCode());
    }
}
