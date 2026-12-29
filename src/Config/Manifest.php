<?php

declare(strict_types=1);

namespace Vpos\Config;

use Vpos\Enum\Capability;
use Vpos\Enum\Currency;
use Vpos\Failure\Config;

/** Driver requirements, supported operations and currencies. */
final readonly class Manifest
{
    /**
     * Declare the driver's fields, capabilities and currencies.
     *
     * @param list<Field> $fields
     * @param list<Capability> $capabilities
     * @param list<Currency> $currencies
     */
    public function __construct(
        public string $driver,
        public array $fields,
        public array $capabilities,
        public array $currencies,
    ) {
    }

    /** Check whether the driver offers this operation. */
    public function supports(Capability $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }

    /** Check whether the driver accepts this currency. */
    public function accepts(Currency $currency): bool
    {
        return in_array($currency, $this->currencies, true);
    }

    /**
     * Reject missing or blank required credentials.
     *
     * @param array<string, mixed> $credentials
     * @throws Config If a required field is missing or empty.
     */
    public function validate(#[\SensitiveParameter] array $credentials): void
    {
        $missing = [];

        foreach ($this->fields as $field) {
            if (!$field->required) {
                continue;
            }

            $value = $field->read($credentials);
            if ($value === null || (is_string($value) && trim($value) === '') || (is_array($value) && $value === [])) {
                $missing[] = $field->path ?? $field->name;
            }
        }

        if ($missing !== []) {
            throw new Config(
                sprintf(
                    '"%s" sürücüsü için eksik zorunlu ayar alanları: %s.',
                    $this->driver,
                    implode(', ', $missing),
                ),
            );
        }
    }
}
