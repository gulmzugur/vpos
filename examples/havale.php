<?php

declare(strict_types=1);

use Vpos\Enum\Currency;
use Vpos\Enum\Direction;
use Vpos\Payment\Account;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Statement\Matcher;
use Vpos\Statement\Transaction;
use Vpos\Vpos;

require __DIR__ . '/../vendor/autoload.php';

$vpos = Vpos::make('havale', [
    'accounts' => [
        new Account(
            id: 'garanti-try',
            bank: 'Garanti BBVA',
            holder: 'Örnek Ticaret A.Ş.',
            iban: 'TR330006100519786457841326',
            currency: Currency::TRY,
        ),
        new Account(
            id: 'isbank-try',
            bank: 'Türkiye İş Bankası',
            holder: 'Örnek Ticaret A.Ş.',
            iban: 'TR320010009999901234567890',
            currency: Currency::TRY,
        ),
    ],
    'ttl' => 'P3D',
    'prefix' => 'SHOP',
    'instructions' => "Lütfen {amount} tutarını aşağıdaki hesaba gönderin.\nBanka: {bank}\nAlıcı: {holder}\nIBAN: {iban}\nAçıklama Kodu: {reference}\nSon tarih: {expires}",
]);

// Müşteri için havale talimatı oluştur
$init = $vpos->pay(new Request(
    order: 'ORD-2026-3001',
    amount: Money::of('450.00', Currency::TRY),
    account: 'garanti-try',
));

if ($init->pending === null || $init->instructions === null) {
    exit(1);
}

$html = $init->instructions->html();
echo 'Talimat HTML boyutu: ', strlen($html), ' bayt · Hesap sayısı: ', count($init->instructions->accounts), "\n";

$iban = $init->instructions->accounts[0]->iban;
$date = new DateTimeImmutable();
$amount = $init->pending->amount;
$description = 'FAST ' . $init->instructions->reference;
$transactions = [
    new Transaction('001', $iban, Direction::CREDIT, $amount, $date, $description),
    new Transaction('002', $iban, Direction::CREDIT, Money::of('440', Currency::TRY), $date, $description),
    new Transaction('003', $iban, Direction::DEBIT, $amount, $date, $description),
    new Transaction('004', $iban, Direction::CREDIT, $amount, $date, $description),
];

$report = (new Matcher())->match([$init->pending], $transactions, processedKeys: ['004']);
if (count($report->matched) !== 1 || count($report->review) !== 1) {
    throw new RuntimeException('Hareketler beklendiği gibi ayrılmadı.');
}

foreach ($report->review as $item) {
    echo 'İnceleme: ', $item->reason, "\n";
}

foreach ($report->matched as $matched) {
    $confirmed = $vpos->confirm($matched->pending, $matched->transaction->amount);
    if (!$confirmed->paid()) {
        throw new RuntimeException("Havale onaylanamadı.");
    }
    echo "Sipariş {$confirmed->order} onaylandı -> {$confirmed->status->value}\n";
}
