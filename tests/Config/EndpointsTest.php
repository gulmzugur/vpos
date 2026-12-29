<?php

declare(strict_types=1);

namespace Vpos\Tests\Config;

use PHPUnit\Framework\TestCase;
use Vpos\Config\Endpoints;
use Vpos\Failure\Config;

final class EndpointsTest extends TestCase
{
    public function testEnvironment(): void
    {
        $settings = [
            'live' => ['api' => 'https://live.test', '3d' => 'https://live.test/pay'],
            'test' => ['api' => 'https://sandbox.test'],
        ];

        $live = new Endpoints($settings, false, 'demo');
        $sandbox = new Endpoints($settings, true, 'demo');

        self::assertSame('https://live.test', $live->require('api'));
        self::assertSame('https://sandbox.test', $sandbox->require('api'));
        self::assertNull($sandbox->optional('3d'));

        $this->expectException(Config::class);
        $sandbox->require('3d');
    }

    public function testLegacy(): void
    {
        $settings = ['live' => ['secure' => 'https://bank.test/pay', '3d_host' => 'https://bank.test/form']];
        $endpoints = new Endpoints($settings, false, 'demo');

        self::assertSame('https://bank.test/pay', $endpoints->require('3d'));
        self::assertSame('https://bank.test/form', $endpoints->require('hosted'));

        $settings['live']['3d'] = 'https://bank.test/new';
        self::assertSame('https://bank.test/new', (new Endpoints($settings, false, 'demo'))->require('3d'));
    }
}
