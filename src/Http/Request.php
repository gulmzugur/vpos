<?php

declare(strict_types=1);

namespace Vpos\Http;

use InvalidArgumentException;
use JsonSerializable;

/** Outbound HTTP request with a timeout in seconds. */
final readonly class Request implements JsonSerializable
{
    /**
     * Validate the HTTP method, destination and timeout.
     *
     * @param array<string, string> $headers
     * @throws InvalidArgumentException If the method, URL or timeout is invalid.
     */
    public function __construct(
        public string $method,
        #[\SensitiveParameter] public string $url,
        #[\SensitiveParameter] public array $headers = [],
        #[\SensitiveParameter] public string $body = '',
        public int $timeout = 30,
    ) {
        Url::validate($url);

        if (!self::token($method)) {
            throw new InvalidArgumentException('Geçersiz HTTP yöntemi.');
        }

        foreach ($headers as $name => $value) {
            if (!self::token($name) || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) !== 0) {
                throw new InvalidArgumentException('Geçersiz HTTP başlığı.');
            }
        }

        if ($timeout < 1) {
            throw new InvalidArgumentException('Zaman aşımı en az 1 saniye olmalıdır.');
        }
    }

    /** Check the HTTP token syntax shared by methods and header names. */
    private static function token(string $value): bool
    {
        return preg_match("/^[A-Za-z0-9!#$%&'*+.^_`|~-]+$/D", $value) === 1;
    }

    /** @return array{method: string, timeout: int} */
    public function __debugInfo(): array
    {
        return ['method' => $this->method, 'timeout' => $this->timeout];
    }

    /** @return array{method: string, timeout: int} */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }
}
