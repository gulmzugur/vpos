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
    'GET /installment/v1/bins/979200' => ['data' => [
        'binNumber' => '979200',
        'cardAssociation' => 'TROY',
        'bankName' => 'Örnek Banka',
        'cardFamilyName' => 'Demo',
        'cardType' => 'CREDIT_CARD',
    ]],
    'GET /installment/v1/installments' => ['data' => ['items' => [[
        'cardFamilyName' => 'Demo',
        'installmentPrices' => [
            ['installmentNumber' => 1, 'totalPrice' => '100.00', 'installmentPrice' => '100.00'],
            ['installmentNumber' => 3, 'totalPrice' => '105.00', 'installmentPrice' => '35.00'],
        ],
    ]]]],
    'POST /payment/v1/card-payments/3ds-init' => ['data' => [
        'paymentId' => 55501,
        'htmlContent' => base64_encode('<form>Demo 3D</form>'),
    ]],
    'POST /payment/v1/card-payments/3ds-complete' => ['data' => [
        'id' => 55501,
        'conversationId' => 'PLAN-1',
        'paidPrice' => '105.00',
        'currency' => 'TRY',
        'paymentStatus' => 'SUCCESS',
    ]],
]);

$vpos = Vpos::make('craftgate', [
    'api' => ['key' => 'demo'],
    'secret' => ['key' => bin2hex(random_bytes(16))],
], sandbox: true, transport: $transport);

$card = new Card('9792000000000001', 12, 2035, '741', 'Demo');
$issuer = $vpos->bin($card->bin());
if ($issuer === null || $issuer->bankName === null) {
    throw new RuntimeException('BIN bilgisi alınamadı.');
}
echo $issuer->bankName, ' · ', $issuer->scheme->value, "\n";

$plans = $vpos->installments($issuer->bin, Money::of('100', Currency::TRY));
$selected = null;
foreach ($plans as $plan) {
    printf("%d × %s = %s TRY\n", $plan->count, $plan->each->format(), $plan->total->format());
    if ($plan->count === 3 && $plan->program === $issuer->cardFamily) {
        $selected = $plan;
    }
}
if ($selected === null) {
    throw new RuntimeException('İstenen taksit seçeneği sunulmadı.');
}

// Müşterinin onayladığı toplamı ve taksit sayısını sunucudaki tekliften alın.
$init = $vpos->pay(new Request(
    order: 'PLAN-1',
    amount: $selected->total,
    card: $card,
    installments: $selected->count,
    redirect: 'https://shop.test/return',
));
if ($init->pending === null || $init->action?->method !== 'HTML') {
    throw new RuntimeException('3D doğrulama başlatılamadı.');
}
echo 'Doğrulama ekranı: ', strlen($init->action->render()), " bayt\n";

// Örnek sağlayıcı dönüşü. Gerçekte dönüş verisini tarayıcıdan alırsınız.
$result = $vpos->complete($init->pending, [
    'paymentId' => '55501', 'conversationId' => 'PLAN-1', 'status' => 'SUCCESS', 'mdStatus' => '1',
]);
if (!$result->paid()) {
    throw new RuntimeException('Taksitli ödeme doğrulanamadı.');
}
echo 'Ödeme: ', $result->status->value, "\n";
