<?php

declare(strict_types=1);

namespace Vpos\Tests\Payment;

use PHPUnit\Framework\TestCase;
use Vpos\Enum\Status;
use Vpos\Payment\Result;

final class ResultTest extends TestCase
{
    public function testStatusHelpers(): void
    {
        self::assertTrue((new Result(Status::PAID, 'S-1'))->paid());
        self::assertTrue((new Result(Status::AUTHORIZED, 'S-1'))->authorized());
        self::assertTrue((new Result(Status::ACTION, 'S-1'))->redirect());
        self::assertTrue((new Result(Status::PENDING, 'S-1'))->pending());
        self::assertTrue((new Result(Status::DECLINED, 'S-1'))->declined());
        self::assertTrue((new Result(Status::FAILED, 'S-1'))->failed());
        self::assertTrue((new Result(Status::UNKNOWN, 'S-1'))->unknown());

        $paid = new Result(Status::PAID, 'S-1');
        self::assertFalse($paid->declined());
        self::assertFalse($paid->failed());
        self::assertFalse($paid->unknown());
        self::assertFalse($paid->pending());
        self::assertFalse($paid->redirect());
        self::assertFalse($paid->authorized());
    }
}
