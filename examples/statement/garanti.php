<?php

declare(strict_types=1);

use Examples\Transport;
use Vpos\Enum\Currency;
use Vpos\Payment\Account;
use Vpos\Statement\Garanti;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../support/Transport.php';

$transport = new Transport([
    'POST /auth/oauth/v2/token' => ['access_token' => 'local'],
    'POST /balancesandmovements/accountinformation/transaction/v1/gettransactions' => [
        'transactions' => [
            [
                'txnCreditDebitIndicator' => 'A',
                'amount' => '149.90',
                'currencyCode' => 'TL',
                'activityDate' => '2026-11-05T10:15:00',
                'explanation' => 'HAVALE VPOS-AA11BB',
                'transactionId' => 'EFT',
                'transactionReferenceId' => 'REF-1',
                'transactionInstanceId' => 'INST-1',
            ],
            [
                'txnCreditDebitIndicator' => 'B',
                'amount' => '25.00',
                'currencyCode' => 'TL',
                'activityDate' => '2026-11-05T11:30:00',
                'explanation' => 'FAST',
                'transactionId' => 'FAST',
                'transactionReferenceId' => 'REF-2',
                'transactionInstanceId' => 'INST-2',
            ],
        ],
    ],
]);
$statement = new Garanti(
    clientId: 'demo',
    clientSecret: bin2hex(random_bytes(16)),
    consentId: 'demo',
    unitNum: '100',
    accountNum: '6299999',
    transport: $transport,
    pageSize: 10,
);

$account = new Account('garanti', 'Garanti BBVA', 'Demo', 'TR330006100519786457841326', Currency::TRY);
$from = new DateTimeImmutable('2026-11-05 00:00:00', new DateTimeZone('Europe/Istanbul'));
$transactions = $statement->transactions($account, $from, $from->setTime(23, 59, 59));

// Bu iterable doğrudan Matcher::match() metoduna da verilebilir.
foreach ($transactions as $transaction) {
    echo $transaction->direction->value, ' ', $transaction->amount->format(), ' ',
        $transaction->amount->currency->value, "\n";
}
