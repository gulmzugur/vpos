<?php

declare(strict_types=1);

use Vpos\Enum\Currency;
use Vpos\Payment\Card;
use Vpos\Payment\Money;
use Vpos\Support\Mask;

require __DIR__ . '/../../vendor/autoload.php';

$card = new Card('4111 1111 1111 1111', 8, 32, '123', 'Demo');
printf("%s · %s · BIN %s · son dört %s · Luhn %s\n",
    $card->scheme()->value, $card->masked(), $card->bin(), $card->last(), $card->luhn() ? 'geçerli' : 'geçersiz');

$currency = Currency::resolve('949') ?? throw new RuntimeException('Para birimi bulunamadı.');
$amount = Money::of('149.90', $currency);
if (!$amount->equals(Money::minor(14990, Currency::TRY))) {
    throw new RuntimeException('Tutarlar farklı.');
}

foreach ([$amount, Money::minor(125, Currency::JPY), Money::minor(1234, Currency::KWD)] as $money) {
    printf("%d alt birim → %s %s (%s)\n", $money->amount, $money->format(),
        $money->currency->value, $money->currency->numeric());
}

// Sadece sentetik veriler. Gerçek kayıtlarda öncelikle güvenli alanları seçin.
$masked = Mask::array(['card' => ['number' => $card->number, 'cvv' => $card->cvv]]);
echo json_encode($masked, JSON_THROW_ON_ERROR), "\n";
echo Mask::text('<Cvv2Val>123</Cvv2Val>'), "\n";
