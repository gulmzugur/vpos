<?php

declare(strict_types=1);

use Vpos\Driver\Fake;
use Vpos\Enum\Code;
use Vpos\Enum\Currency;
use Vpos\Payment\Card;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Vpos;

require __DIR__ . '/../vendor/autoload.php';

$vpos = Vpos::fake();

// Ödeme isteği (tutar her zaman en küçük birimde tam sayı olarak tutulur)
$request = new Request(
    order: 'ORD-2026-1001',
    amount: Money::of('149.90', Currency::TRY),
    card: new Card('9792000000000001', 12, 2035, '741', 'Test Kullanıcı'),
    installments: 3,
    redirect: 'https://magaza.test/payments/callback',
    cancel: 'https://magaza.test/payments/cancel',
    ip: '127.0.0.1',
    email: 'musteri@magaza.test',
    name: 'Test Kullanıcı',
);

// 3D sürecini başlat
$init = $vpos->pay($request);

if (!$init->redirect() || $init->pending === null || $init->action === null) {
    fwrite(STDERR, "3D başlatılamadı: " . ($init->error->message ?? 'Bilinmeyen hata') . PHP_EOL);
    exit(1);
}

// Pending kaydını JSON olarak veritabanında/session'da sakla (PAN/CVV içermez)
$stored = json_encode($init->pending->array(), JSON_THROW_ON_ERROR);
// Tarayıcıya gönderilecek otomatik POST HTML formu:
$html = $init->action->render();
echo 'Yönlendirme HTML uzunluğu: ' . strlen($html) . " bayt\n";

// Banka callback'i geldiğinde Pending kaydını geri yükle
/** @var array<string, mixed> $decoded */
$decoded = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
$pending = Pending::from($decoded);

// Bankadan gelen imzalı POST verisi (simülasyon)
$callback = Fake::sign($pending);

$tampered = $callback;
$tampered['amount'] = '1';
if ($vpos->complete($pending, $tampered)->error?->code !== Code::SIGNATURE) {
    throw new RuntimeException('Değiştirilen yanıt reddedilmedi.');
}

$result = $vpos->complete($pending, $callback);
if (!$result->paid()) {
    throw new RuntimeException('Ödeme tamamlanamadı.');
}

// Fake tekrarları bellekte izler. Uygulamada sipariş durumunu atomik olarak güncelleyin.
$duplicate = $vpos->complete($pending, $callback);
if ($duplicate->error?->remote !== 'DUPLICATE') {
    throw new RuntimeException('Tekrarlanan yanıt reddedilmedi.');
}

echo "Geçersiz imza reddedildi. Ödeme bir kez onaylandı.\n";
