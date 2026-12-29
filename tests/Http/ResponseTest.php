<?php

declare(strict_types=1);

namespace Vpos\Tests\Http;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Vpos\Http\Response;

final class ResponseTest extends TestCase
{
    public function testResponseHeaderAndOkStatus(): void
    {
        $ok = new Response(201, '{"ok":true}', ['Content-Type' => 'application/json', 'X-Trace' => 'abc']);
        self::assertTrue($ok->ok());
        self::assertSame('application/json', $ok->header('content-type'));
        self::assertSame('abc', $ok->header('X-TRACE'));
        self::assertNull($ok->header('X-Missing'));

        self::assertFalse((new Response(400, ''))->ok());
        self::assertFalse((new Response(500, ''))->ok());
    }

    #[Group('security')]
    public function testResponseExposesOnlyStatusInDiagnostics(): void
    {
        $response = new Response(200, 'private', ['Set-Cookie' => 'private']);
        self::assertStringNotContainsString('private', print_r($response, true));
        self::assertSame('{"status":200}', json_encode($response, JSON_THROW_ON_ERROR));
        self::assertSame('private', $response->body);
        self::assertSame('private', $response->header('Set-Cookie'));
    }
}
