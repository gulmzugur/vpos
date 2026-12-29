<?php

declare(strict_types=1);

namespace Vpos\Config;

use Vpos\Failure\Config;

/** Resolves typed settings from a driver's declared fields. */
final readonly class Credentials
{
    /** @var array<string, mixed> */
    private array $values;

    /**
     * Read only fields declared by the driver.
     *
     * @param array<string, mixed> $credentials
     */
    public function __construct(Manifest $manifest, #[\SensitiveParameter] array $credentials)
    {
        $values = [];
        foreach ($manifest->fields as $field) {
            $values[$field->path ?? $field->name] = $field->read($credentials);
        }
        $this->values = $values;
    }

    /**
     * Omit credential values from debug output.
     *
     * @return array{}
     */
    public function __debugInfo(): array
    {
        return [];
    }

    /** Look up a declared setting by its path. */
    public function value(string $path): mixed
    {
        return $this->values[$path] ?? null;
    }

    /** Enable an option only when explicitly set to true. */
    public function enabled(string $path): bool
    {
        return $this->value($path) === true;
    }

    /**
     * Read a nonblank string or use the supplied default.
     *
     * @throws Config If the value is missing and no default is available.
     */
    public function string(string $path, ?string $default = null): string
    {
        $value = $this->value($path);
        if (is_string($value) && trim($value) !== '') {
            return $value;
        }

        return $default ?? throw new Config(sprintf('"%s" alanı zorunludur.', $path));
    }
}
