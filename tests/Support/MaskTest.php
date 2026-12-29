<?php

declare(strict_types=1);

namespace Vpos\Tests\Support;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Vpos\Support\Mask;

final class MaskTest extends TestCase
{
    #[Group('security')]
    public function testRedactsArraysAndRawText(): void
    {
        $masked = Mask::array([
            'pan' => '9792001234567890',
            'cvv' => '987',
            'storeKey' => 'SUPER_SECRET',
            'merchant' => ['key' => 'secret', 'salt' => 'private'],
            'app' => ['secret' => 'hidden'],
            'Authorization' => 'Bearer token',
            'nested' => [
                'password' => 'p@ss',
                'note' => 'Kart 4000001234567890 ve <Cvv2Val>456</Cvv2Val>',
            ],
        ]);

        self::assertSame('979200******7890', $masked['pan']);
        self::assertSame('***', $masked['cvv']);
        self::assertSame('***', $masked['storeKey']);
        self::assertSame(['key' => '***', 'salt' => '***'], $masked['merchant']);
        self::assertSame(['secret' => '***'], $masked['app']);
        self::assertSame('***', $masked['Authorization']);
        self::assertIsArray($masked['nested']);
        self::assertSame('***', $masked['nested']['password']);
        self::assertSame('Kart 400000******7890 ve <Cvv2Val>***</Cvv2Val>', $masked['nested']['note']);
    }

    #[Group('security')]
    public function testRedactsProviderTokensAndFormattedNumbers(): void
    {
        foreach (['cardToken', 'cardUserKey', 'access_token', 'clientSecret', 'X-Api-Key', 'paytr_token'] as $key) {
            self::assertSame([$key => '***'], Mask::array([$key => 'private']));
        }
        self::assertSame('Kart 411111******1111', Mask::text('Kart 4111 1111 1111 1111'));
        self::assertSame('411111******1111', Mask::text('4111-1111-1111-1111'));
        self::assertSame('**********', Mask::pan('1234567890'));
    }
}
