<?php

declare(strict_types=1);

use Examples\Transport;
use Vpos\Driver\Nestpay\Driver;
use Vpos\Driver\Provider;
use Vpos\Enum\Currency;
use Vpos\Failure\Config;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Vpos;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../support/Transport.php';

// Aynı sürücüyü farklı bir banka tanımıyla kullanın.
Vpos::extend('demo', Driver::class, [
    'name' => 'Örnek Banka',
    'test' => ['api' => 'https://bank.test/api', '3d' => 'https://bank.test/3d'],
]);

try {
    $provider = new Provider('demo');
    $credentials = [
        'client' => ['id' => '10001'],
        'username' => 'demo',
        'password' => bin2hex(random_bytes(16)),
        'store' => ['key' => bin2hex(random_bytes(16))],
        'currencies' => [Currency::TRY],
    ];
    $provider->manifest->validate($credentials);
    $vpos = Vpos::make($provider->id, $credentials, sandbox: true, transport: new Transport());
    echo $provider->definition['name'], ' → ', $vpos->driver()::class, "\n";

    $result = $vpos->pay(new Request(
        order: 'DEMO-1',
        amount: Money::of('75.00', Currency::TRY),
        redirect: 'https://shop.test/return',
        hosted: true,
    ));
    if (!$result->redirect() || $result->action?->url !== 'https://bank.test/3d') {
        throw new RuntimeException('Beklenen test adresi seçilmedi.');
    }
    echo 'Ödeme adresi: ', $result->action->url, "\n";

    try {
        $vpos->pay(new Request('DEMO-2', Money::of('75', Currency::EUR), hosted: true));
        throw new RuntimeException('Para birimi kısıtı uygulanmadı.');
    } catch (Config $error) {
        echo 'Beklenen ret: ', $error->getMessage(), "\n";
    }
} finally {
    // reset() bu süreçteki tüm özel kayıtları temizler.
    Vpos::reset();
}
