<?php

declare(strict_types=1);

use Examples\Transport;
use Vpos\Enum\Currency;
use Vpos\Enum\Status;
use Vpos\Payment\Card;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Vpos;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/Transport.php';

$amount = Money::of('149.90', Currency::TRY);
$card = new Card('9792000000000001', 12, 2035, '741', 'Demo');

// Üç ayrı sipariş. Her birinin sağlayıcı işlem numarası farklı.
foreach (['CAPTURE' => 7101, 'CANCEL' => 7102, 'REFUND' => 7103] as $order => $id) {
    $payment = ['id' => $id, 'conversationId' => $order, 'paymentStatus' => 'SUCCESS'];
    $transport = new Transport([
        'POST /payment/v1/card-payments' => ['data' => $payment],
        "POST /payment/v1/card-payments/$id/post-auth" => ['data' => $payment],
        "GET /payment/v1/card-payments/$id" => ['data' => $payment],
        'POST /payment/v1/refunds' => ['data' => ['status' => 'SUCCESS']],
    ]);
    $vpos = Vpos::make('craftgate', [
        'api' => ['key' => 'demo'],
        'secret' => ['key' => bin2hex(random_bytes(16))],
    ], sandbox: true, transport: $transport);

    $sale = $vpos->pay(new Request(
        order: $order,
        amount: $amount,
        card: $card,
        secure: false,
        capture: $order !== 'CAPTURE',
    ));
    $reference = $sale->transaction;
    if ($reference === null) {
        throw new RuntimeException('İşlem numarası yok. Satış sonrası işlem durduruldu.');
    }
    echo $order, ' · ', $sale->status->value;

    if ($order === 'CAPTURE') {
        if (!$sale->authorized()) {
            throw new RuntimeException('Ön provizyon alınamadı.');
        }
        $result = $vpos->capture($order, $amount, $reference);
        if (!$result->paid()) {
            throw new RuntimeException('Provizyon kapatılamadı.');
        }
        // Craftgate sorgusu sağlayıcı işlem numarasını kullanır.
        $check = $vpos->query($reference);
        if (!$check->paid() || $check->order !== $order) {
            throw new RuntimeException('Sipariş teyit edilemedi.');
        }
        echo ' → ', $result->status->value, " → sorgu doğrulandı\n";
        continue;
    }

    if (!$sale->paid()) {
        throw new RuntimeException('Satış tamamlanmadı.');
    }
    $result = match ($order) {
        'CANCEL' => $vpos->cancel($order, reference: $reference),
        'REFUND' => $vpos->refund($order, $amount, $reference),
    };
    $expected = $order === 'CANCEL' ? Status::CANCELLED : Status::REFUNDED;
    if ($result->status !== $expected) {
        throw new RuntimeException('Satış sonrası işlem tamamlanmadı.');
    }
    echo ' → ', $result->status->value, "\n";
}
