<?php

declare(strict_types=1);

use Examples\Transport;
use Vpos\Enum\Currency;
use Vpos\Enum\Status;
use Vpos\Payment\Money;
use Vpos\Vpos;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../support/Transport.php';

// İlk tahsilatın sipariş numarası ve Paynet xact_id değeri uygulamada kayıtlı.
$order = 'ORDER-502';
$reference = '502';
$transport = new Transport([
    'POST /v1/transaction/reversed_request' => ['code' => '0'],
    'POST /v1/transaction/detail' => ['code' => '0', 'Data' => [[
        'xact_id' => $reference,
        'is_succeed' => true,
        'transaction_type' => '1',
        'amount' => '150.00',
        'reversal_remain_amount' => '100.00',
    ]]],
]);
$vpos = Vpos::make('paynet', ['secret' => ['key' => 'demo']], sandbox: true, transport: $transport);
$refund = $vpos->refund($order, Money::of('50', Currency::TRY), $reference);
if ($refund->status !== Status::REFUNDED) {
    throw new RuntimeException('İade onaylanmadı.');
}

// İade talebinin sonucu ile siparişin toplam iade durumu farklı olabilir.
$check = $vpos->query($order);
if ($check->status !== Status::PARTIAL || $check->transaction !== $reference) {
    throw new RuntimeException('Kısmi iade teyit edilemedi.');
}
echo 'İade talebi: ', $refund->status->value, ' · Sipariş: ', $check->status->value, "\n";
