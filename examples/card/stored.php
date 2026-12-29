<?php

declare(strict_types=1);

use Examples\Transport;
use Vpos\Enum\Currency;
use Vpos\Payment\Card;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Vpos;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../support/Transport.php';

$transport = new Transport([
    'POST /payment/v1/cards' => ['data' => [
        'cardToken' => 'demo-card', 'cardUserKey' => 'demo-customer',
        'binNumber' => '979200', 'lastFourDigits' => '0001',
    ]],
    'POST /payment/v1/card-payments' => ['data' => ['id' => 88801, 'paymentStatus' => 'SUCCESS']],
    'POST /payment/v1/cards/delete' => ['data' => ['status' => 'SUCCESS']],
]);

$vpos = Vpos::make('craftgate', [
    'api' => ['key' => 'demo'],
    'secret' => ['key' => bin2hex(random_bytes(16))],
], sandbox: true, transport: $transport);

// Müşteri izin verdikten sonra kartı sağlayıcıda saklayın.
$stored = $vpos->store(new Card('9792000000000001', 12, 2035, '741', 'Demo'), 'demo-customer');
echo 'Saklanan kart: **** ', $stored->last, "\n";

// Sonraki dönemde müşteriye ait token ve sağlayıcı müşteri anahtarını kullanın.
$result = $vpos->recur(new Request(
    order: 'SUB-2030-01',
    amount: Money::of('89.90', Currency::TRY),
    token: $stored->token,
    description: 'Aylık üyelik',
    meta: ['cardUserKey' => $stored->customer],
));
if (!$result->paid()) {
    throw new RuntimeException('Kayıtlı karttan tahsilat gerçekleşmedi.');
}
echo 'Üyelik tahsilatı: ', $result->status->value, "\n";

// Kart silme ayrı bir müşteri talebidir.
if (!$vpos->forget($stored->token, $stored->customer)) {
    throw new RuntimeException('Kart silinemedi.');
}
echo "Kart silindi.\n";
