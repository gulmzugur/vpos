<?php

declare(strict_types=1);

namespace Vpos\Http;

use JsonSerializable;

/** HTTP status, response body and headers. */
final readonly class Response implements JsonSerializable
{
    /**
     * Store the response status, body and headers.
     *
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        #[\SensitiveParameter] public string $body,
        #[\SensitiveParameter] public array $headers = [],
    ) {
    }

    /** Look up a header without regard to case. */
    public function header(string $name): ?string
    {
        $needle = strtolower($name);

        foreach ($this->headers as $key => $value) {
            if (strtolower($key) === $needle) {
                return $value;
            }
        }

        return null;
    }

    /** Check for a successful HTTP status. */
    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** @return array{status: int} */
    public function __debugInfo(): array
    {
        return ['status' => $this->status];
    }

    /** @return array{status: int} */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }
}
