<?php

declare(strict_types=1);

use Examples\Transport;
use Vpos\Enum\Code;
use Vpos\Enum\Currency;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Support\Sign;
use Vpos\Vpos;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/Transport.php';

$key = bin2hex(random_bytes(16));
$salt = bin2hex(random_bytes(16));
$transport = new Transport([
    'POST /odeme/api/get-token' => ['status' => 'success', 'token' => 'local'],
]);
$vpos = Vpos::make('paytr', [
    'merchant' => ['id' => '100001', 'key' => $key, 'salt' => $salt],
], sandbox: true, transport: $transport);

$order = 'ORD4001';
$amount = Money::of('149.90', Currency::TRY);
$init = $vpos->pay(new Request(
    order: $order,
    amount: $amount,
    hosted: true,
    redirect: 'https://shop.test/return',
));
if (!$init->redirect() || $init->action === null) {
    throw new RuntimeException('PayTR iFrame başlatılamadı.');
}
echo "iFrame adresi hazır. Ödeme bildirimi bekleniyor.\n";

// PayTR sunucusunun gönderdiği imzalı formu yerel olarak üretin.
$total = (string) $amount->amount;
$fields = [
    'merchant_oid' => $order,
    'status' => 'success',
    'total_amount' => $total,
    'hash' => Sign::hmacSha256Base64($order . $salt . 'success' . $total, $key),
];
$headers = ['Content-Type' => 'application/x-www-form-urlencoded'];
$payload = http_build_query($fields);
$fields['total_amount'] = '1';
$invalid = $vpos->webhook(http_build_query($fields), $headers);
if ($invalid->error?->code !== Code::SIGNATURE) {
    throw new RuntimeException('Geçersiz imza reddedilmedi.');
}

// Bu örnekte tek çekim tutarı sipariş tutarına eşit.
$processed = [];
foreach ([$payload, $payload] as $body) {
    $result = $vpos->webhook($body, $headers);
    if (!$result->paid() || $result->order !== $order || ($result->raw['total_amount'] ?? null) !== $total) {
        throw new RuntimeException('Bildirim siparişle eşleşmedi.');
    }

    // Gerçek uygulamada bu kontrol ve güncellemeyi tek veritabanı işleminde yapın.
    if (isset($processed[$result->order])) {
        echo "Tekrar bildirim atlandı.\n";
        continue;
    }

    $processed[$result->order] = true;
    echo $result->order, ' → ', $result->status->value, "\n";
}
