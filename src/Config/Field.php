<?php

declare(strict_types=1);

namespace Vpos\Config;

/** Describes a setting and its optional nested path. */
final readonly class Field
{
    /** Define a configuration field and its validation metadata. */
    public function __construct(
        public string $name,
        public string $label,
        public bool $required = true,
        public bool $secret = false,
        public string $type = 'string',
        public mixed $default = null,
        public ?string $description = null,
        public ?string $path = null,
    ) {
    }

    /**
     * Read the nested setting with a fallback to its original name.
     *
     * @param array<string, mixed> $credentials
     */
    public function read(#[\SensitiveParameter] array $credentials): mixed
    {
        if ($this->path === null) {
            return $credentials[$this->name] ?? null;
        }

        $value = $credentials;
        foreach (explode('.', $this->path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return $credentials[$this->name] ?? null;
            }
            $value = $value[$key];
        }

        return $value;
    }
}
