<?php

declare(strict_types=1);

use Examples\Transport;
use Vpos\Enum\Currency;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Vpos;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../support/Transport.php';

$transport = new Transport([
    'POST /payment/v1/checkout-payments/init' => ['data' => [
        'token' => 'demo-session', 'pageUrl' => 'https://checkout.test/session',
    ]],
    'GET /payment/v1/checkout-payments/demo-session' => ['data' => [
        'id' => 77701, 'conversationId' => 'HOST-1', 'paymentStatus' => 'SUCCESS',
        'currency' => 'TRY', 'paidPrice' => '149.90',
    ]],
]);

$vpos = Vpos::make('craftgate', [
    'api' => ['key' => 'demo'],
    'secret' => ['key' => bin2hex(random_bytes(16))],
], sandbox: true, transport: $transport);

$init = $vpos->pay(new Request(
    order: 'HOST-1',
    amount: Money::of('149.90', Currency::TRY),
    hosted: true,
    redirect: 'https://shop.test/return',
    email: 'demo@shop.test',
));
if ($init->pending === null || $init->action?->method !== 'GET') {
    throw new RuntimeException('Ödeme sayfası hazırlanamadı.');
}
echo 'Yönlendirme: ', $init->action->method, ' · ', strlen($init->action->render()), " bayt\n";

// Dönüşteki token ile sağlayıcıdan sonucu sorgulayan complete() çağrılır.
$result = $vpos->complete($init->pending, ['token' => 'demo-session']);
if (!$result->paid()) {
    throw new RuntimeException('Ödeme doğrulanamadı.');
}
echo $result->order, ' → ', $result->status->value, "\n";
