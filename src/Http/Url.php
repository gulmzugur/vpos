<?php

declare(strict_types=1);

namespace Vpos\Http;

use InvalidArgumentException;

/** Validate destinations for server requests and browser actions. */
final class Url
{
    /** Require an absolute HTTPS URL without embedded credentials. */
    public static function validate(#[\SensitiveParameter] string $url): void
    {
        if (
            !str_starts_with(strtolower($url), 'https://')
            || str_contains($url, '\\')
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || parse_url($url, PHP_URL_USER) !== null
        ) {
            throw new InvalidArgumentException('Ödeme adresi kullanıcı bilgisi içermeyen geçerli bir HTTPS adresi olmalıdır.');
        }
    }
}
