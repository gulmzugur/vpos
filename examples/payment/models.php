<?php

declare(strict_types=1);

use Examples\Transport;
use Vpos\Driver\Nestpay\Signer;
use Vpos\Enum\Currency;
use Vpos\Http\Response;
use Vpos\Payment\Card;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Vpos;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../support/Transport.php';

$key = bin2hex(random_bytes(16));
foreach (['3d', '3d_pay', '3d_pay_hosting'] as $index => $model) {
    $order = 'BANK-' . $index;
    // Yalnızca standart 3D akışında doğrulamadan sonra XML provizyonu gerekir.
    $transport = new Transport($model === '3d' ? [
        'POST /fim/api' => new Response(200, "<CC5Response><OrderId>$order</OrderId>
            <Response>Approved</Response><ProcReturnCode>00</ProcReturnCode>
            <TransId>701</TransId></CC5Response>"),
    ] : []);
    $vpos = Vpos::make('isbank', [
        'client' => ['id' => '10001'],
        'username' => 'demo',
        'password' => bin2hex(random_bytes(16)),
        'store' => ['key' => $key, 'type' => $model],
    ], sandbox: true, transport: $transport);

    $hosted = $model === '3d_pay_hosting';
    $init = $vpos->pay(new Request(
        order: $order,
        amount: Money::of('120.00', Currency::TRY),
        card: $hosted ? null : new Card('9792000000000001', 12, 2035, '741', 'Demo'),
        redirect: 'https://shop.test/return',
        cancel: 'https://shop.test/cancel',
        hosted: $hosted,
    ));
    if ($init->action?->method !== 'POST' || $init->pending === null) {
        throw new RuntimeException('Banka formu hazırlanamadı.');
    }

    // Bu bölüm yalnızca bankanın göndereceği imzalı yanıtı taklit eder.
    $callback = [
        'clientid' => '10001', 'oid' => $order, 'amount' => '120.00', 'currency' => '949',
        'mdStatus' => '1', 'md' => 'demo', 'eci' => '05', 'xid' => 'demo', 'cavv' => 'demo',
    ];
    if ($model !== '3d') {
        $callback += ['Response' => 'Approved', 'ProcReturnCode' => '00', 'TransId' => '702'];
    }
    $callback['HASH'] = Signer::hashV3($callback, $key);

    $result = $vpos->complete($init->pending, $callback);
    if (!$result->paid()) {
        throw new RuntimeException('Banka dönüşü doğrulanamadı.');
    }
    echo $model, ' · ', $hosted ? 'banka kart ekranı' : 'mağaza kart ekranı', ' → ', $result->status->value, "\n";
}
