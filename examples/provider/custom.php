<?php

declare(strict_types=1);

use Examples\Checkout;
use Examples\Transport;
use Vpos\Enum\Currency;
use Vpos\Http\Response;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Vpos;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../support/Checkout.php';
require __DIR__ . '/../support/Transport.php';

Vpos::extend('demo', Checkout::class, [
    'name' => 'Demo Checkout',
    'test' => ['api' => 'https://api.test/session', 'hosted' => 'https://pay.test/start'],
]);

try {
    $transport = new Transport([
        'POST /session' => new Response(200, '<Response><Session>local</Session></Response>'),
    ]);
    $vpos = Vpos::make('demo', [
        'api' => ['key' => bin2hex(random_bytes(16))],
    ], sandbox: true, transport: $transport);

    $result = $vpos->pay(new Request('DEMO-1', Money::of('25', Currency::TRY), hosted: true));
    if (!$result->redirect() || $result->action?->method !== 'GET' || $result->pending === null) {
        throw new RuntimeException('Ödeme oturumu başlatılamadı.');
    }
    echo $result->order, " için ödeme ekranı hazır. Müşteri işlemi bekleniyor.\n";
} finally {
    Vpos::reset();
}
