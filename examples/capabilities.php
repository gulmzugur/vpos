<?php

declare(strict_types=1);

use Vpos\Driver\Provider;
use Vpos\Enum\Capability;
use Vpos\Enum\Currency;
use Vpos\Vpos;

require __DIR__ . '/../vendor/autoload.php';

$providers = Vpos::providers();
$id = $argv[1] ?? null;
if ($id !== null && !isset($providers[$id])) {
    fwrite(STDERR, "Bilinmeyen sağlayıcı. Liste için php examples/capabilities.php çalıştırın.\n");
    exit(1);
}

foreach ($providers as $key => $definition) {
    if ($id !== null && $key !== $id) {
        continue;
    }

    $provider = new Provider($key);
    $manifest = $provider->manifest;
    $features = array_map(static fn (Capability $item): string => $item->value, $manifest->capabilities);
    printf("%-18s %-15s %s\n", $key, $manifest->driver, implode(', ', $features));

    if ($id === null) {
        continue;
    }

    echo "\n", $definition['name'], ' · ', $definition['driver'], "\n";
    echo 'Para birimleri: ', implode(', ', array_column($manifest->currencies, 'value')), "\n";
    echo 'TRY: ', $manifest->accepts(Currency::TRY) ? 'var' : 'yok', "\n";
    echo 'İade: ', $manifest->supports(Capability::REFUND) ? 'var' : 'yok', "\n";
    foreach ($manifest->fields as $field) {
        printf("%-24s %-9s %-6s %s\n", $field->path ?? $field->name,
            $field->required ? 'zorunlu' : 'isteğe bağlı', $field->secret ? 'gizli' : '', $field->label);
    }
}
