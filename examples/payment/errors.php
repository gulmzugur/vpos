<?php

declare(strict_types=1);

use Examples\Transport;
use Vpos\Driver\Fake;
use Vpos\Enum\Code;
use Vpos\Enum\Currency;
use Vpos\Enum\Status;
use Vpos\Failure\Transport as Network;
use Vpos\Failure\Unsupported;
use Vpos\Payment\Card;
use Vpos\Payment\Error;
use Vpos\Payment\Money;
use Vpos\Payment\Request;
use Vpos\Payment\Result;
use Vpos\Vpos;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../support/Transport.php';

$transport = new Transport([
    'POST /payment/v1/card-payments' => new Network('Demo timeout', timeout: true, sent: true),
]);

$vpos = Vpos::make('craftgate', [
    'api' => ['key' => 'demo'],
    'secret' => ['key' => bin2hex(random_bytes(16))],
], sandbox: true, transport: $transport);

$amount = Money::of('40', Currency::TRY);
$result = $vpos->pay(new Request(
    order: 'TIMEOUT-1',
    amount: $amount,
    card: new Card('9792000000000001', 12, 2035, '741', 'Demo'),
    secure: false,
));
if (!$result->unknown()) {
    throw new RuntimeException('Belirsiz işlem bekleniyordu.');
}
echo $result->status->value, " → Tekrar çekim yapmadan sağlayıcı kaydıyla mutabakat bekle.\n";

// Fake, hata senaryolarını ve çağrı sırasını uygulama testlerinde denemek içindir.
$driver = new Fake();
$driver->queue(new Result(Status::DECLINED, 'DEMO-1', $amount, error: new Error(Code::FUNDS)));
$fake = Vpos::fake($driver);
$declined = $fake->pay(new Request('DEMO-1', $amount));
if (!$declined->declined() || $declined->error === null) {
    throw new RuntimeException('Kart reddi bekleniyordu.');
}
echo $declined->error->message, ' · Yeni deneme seçeneği: ', $declined->error->retry ? 'var' : 'yok', "\n";
echo 'Kaydedilen işlem sayısı: ', count($driver->recorded()), "\n";

try {
    $fake->bin('979200');
    throw new RuntimeException('Desteklenmeyen işlem bekleniyordu.');
} catch (Unsupported) {
    echo "Bu sürücü BIN sorgusunu desteklemiyor.\n";
}
