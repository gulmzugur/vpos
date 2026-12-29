<?php

declare(strict_types=1);

use Examples\Transport;
use Vpos\Enum\Currency;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Support\Sign;
use Vpos\Vpos;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../support/Transport.php';

$transport = new Transport([
    'POST /craftlink/v1/products' => ['data' => [
        'id' => 9100, 'token' => 'demo-link', 'url' => 'https://checkout.test/product',
    ]],
]);
$key = bin2hex(random_bytes(16));
$vpos = Vpos::make('craftgate', [
    'webhook' => ['key' => $key],
    'api' => ['key' => 'demo'],
    'secret' => ['key' => bin2hex(random_bytes(16))],
], sandbox: true, transport: $transport);

$link = $vpos->link(new Request(
    order: 'LINK-1',
    amount: Money::of('245.00', Currency::TRY),
    description: 'Atölye kaydı',
    installments: 3,
));
if (!$link->redirect() || $link->pending === null || $link->action?->url === null) {
    throw new RuntimeException('Bağlantı oluşturulamadı.');
}
echo 'Ödeme bağlantısı hazır. Sipariş: ', $link->pending->order, ' · ', $link->status->value, "\n";

// Bağımsız bir ödeme bildirimi. payloadId ürün bağlantısının kimliği değildir.
$event = ['eventType' => 'API_AUTH', 'eventTimestamp' => '1700000000', 'status' => 'SUCCESS', 'payloadId' => '77701'];
$payload = json_encode($event, JSON_THROW_ON_ERROR);
$signature = Sign::hmacSha256Base64(implode('', $event), $key);
$notice = $vpos->webhook($payload, ['x-cg-signature-v1' => $signature]);
if (!$notice->paid() || $notice->transaction === null) {
    throw new RuntimeException('Bildirim doğrulanamadı.');
}
echo 'İmzalı bildirim alındı. Sipariş eşleşmesi bekleniyor.', "\n";
