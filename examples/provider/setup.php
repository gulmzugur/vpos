<?php

declare(strict_types=1);

use Examples\Transport;
use Vpos\Driver\Provider;
use Vpos\Enum\Currency;
use Vpos\Payment\Account;
use Vpos\Vpos;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../support/Transport.php';

// Ayar formundaki noktalı alan yollarını iç içe dizilere dönüştürün.
foreach (array_keys(Vpos::providers()) as $id) {
    $manifest = (new Provider($id))->manifest;
    $credentials = [];
    foreach ($manifest->fields as $field) {
        if (!$field->required) {
            continue;
        }

        $path = $field->path ?? $field->name;
        $value = match ($path) {
            'accounts' => [new Account('demo', 'Banka', 'Demo', 'TR330006100519786457841326', Currency::TRY)],
            'instructions' => '{amount} {iban} {reference}',
            'email' => 'demo@shop.test',
            default => $field->secret ? bin2hex(random_bytes(16)) : '100001',
        };

        // Örneğin merchant.id alanı ['merchant' => ['id' => '100001']] olur.
        $keys = explode('.', $path);
        $root = array_shift($keys);
        foreach (array_reverse($keys) as $key) {
            $value = [$key => $value];
        }
        $existing = $credentials[$root] ?? null;
        $credentials[$root] = is_array($existing) && is_array($value)
            ? array_replace_recursive($existing, $value)
            : $value;
    }

    $manifest->validate($credentials);
    $vpos = Vpos::make($id, $credentials, sandbox: true, transport: new Transport());
    echo $id, ' → ', $vpos->driver()::class, "\n";
}
