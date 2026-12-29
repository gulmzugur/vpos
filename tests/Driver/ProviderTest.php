<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Vpos\Driver\Fake;
use Vpos\Driver\Provider;
use Vpos\Failure\Config;
use Vpos\Tests\Support\Transport;
use Vpos\Vpos;

final class ProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        Vpos::reset();
    }

    public function testOverride(): void
    {
        $original = (new Provider('garanti'))->definition;
        Vpos::extend('garanti', Fake::class, ['name' => 'Local']);

        self::assertSame(['driver' => Fake::class, 'name' => 'Local'], (new Provider('garanti'))->definition);
        self::assertSame((new Provider('garanti'))->definition, Vpos::providers()['garanti']);

        Vpos::reset();
        self::assertSame($original, (new Provider('garanti'))->definition);
    }

    public function testSelection(): void
    {
        $original = new Provider('garanti');
        Vpos::extend('garanti', Fake::class);

        $selected = new Provider('garanti');
        self::assertSame('garanti', $original->manifest->driver);
        self::assertSame('fake', $selected->manifest->driver);
        self::assertInstanceOf(Fake::class, $selected->driver([], true, new Transport()));
    }

    #[Group('security')]
    public function testCatalog(): void
    {
        foreach (Provider::all() as $provider => $definition) {
            self::assertNotSame('', $definition['name'], $provider);
            self::assertNotSame('', $definition['driver']::manifest()->driver, $provider);

            foreach (['live', 'test'] as $environment) {
                foreach ($definition[$environment] ?? [] as $key => $url) {
                    self::assertContains($key, ['api', '3d', 'hosted', 'query'], $provider);
                    self::assertStringStartsWith('https://', $url, $provider);
                }
            }
        }
    }

    public function testBlank(): void
    {
        $this->expectException(Config::class);
        Vpos::extend(' ', Fake::class);
    }
}
