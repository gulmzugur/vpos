<?php

declare(strict_types=1);

namespace Vpos\Tests\Http;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Vpos\Http\Request;

final class RequestTest extends TestCase
{
    public function testRequestValidation(): void
    {
        $request = new Request('POST', 'https://api.test/pay', ['Accept' => 'application/json'], '{}', 15);
        self::assertSame('POST', $request->method);
        self::assertSame(15, $request->timeout);

        $this->expectException(InvalidArgumentException::class);
        new Request('', 'https://api.test/pay');
    }

    public function testRequestRejectsZeroTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request('GET', 'https://api.test/pay', timeout: 0);
    }

    #[Group('security')]
    public function testRequiresHttps(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request('POST', 'http://bank.test/pay');
    }

    #[Group('security')]
    public function testRejectsCredentialsInUrl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request('GET', 'https://demo:local@bank.test/pay');
    }

    #[Group('security')]
    public function testRejectsMalformedMethod(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request('POST NOW', 'https://bank.test/pay');
    }

    #[Group('security')]
    public function testRejectsMalformedHeaderName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request('GET', 'https://bank.test', ['Bad Header' => 'test']);
    }

    #[Group('security')]
    public function testRejectsMultilineHeader(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request('GET', 'https://bank.test', ['Authorization' => "demo\r\nvalue"]);
    }

    #[Group('security')]
    public function testHidesRequestDetailsWithoutChangingPayload(): void
    {
        $request = new Request('POST', 'https://bank.test/session/private', ['X-Api-Key' => 'private'], 'private');
        self::assertStringNotContainsString('private', print_r($request, true));
        self::assertStringNotContainsString('private', json_encode($request, JSON_THROW_ON_ERROR));
        self::assertSame('private', $request->body);
        self::assertSame('private', $request->headers['X-Api-Key']);
    }
}
