<?php

declare(strict_types=1);

namespace Vpos\Config;

use Vpos\Driver\Provider;
use Vpos\Failure\Config;

/**
 * Selects the provider environment and resolves legacy endpoint names.
 *
 * @phpstan-import-type Settings from Provider
 */
final readonly class Endpoints
{
    /** @var array<string, string> */
    private array $urls;

    /** @var 'live'|'test' */
    private string $environment;

    /**
     * Select live or sandbox URLs for one driver.
     *
     * @param Settings $definition
     */
    public function __construct(array $definition, bool $sandbox, private string $provider)
    {
        $this->environment = $sandbox ? 'test' : 'live';
        $this->urls = $definition[$this->environment] ?? [];
    }

    /**
     * Resolve a URL, including previous endpoint names.
     *
     * @return non-empty-string|null
     */
    public function optional(string $key): ?string
    {
        $url = $this->urls[$key] ?? match ($key) {
            '3d' => $this->urls['secure'] ?? null,
            'hosted' => $this->urls['3d_host'] ?? null,
            default => null,
        };

        return $url === '' ? null : $url;
    }

    /**
     * Resolve a required URL for the selected environment.
     *
     * @return non-empty-string
     * @throws Config If the URL is missing or empty.
     */
    public function require(string $key): string
    {
        return $this->optional($key) ?? throw new Config(sprintf(
            '"%s" için "%s" ortamında "%s" uç noktası tanımlı değil.',
            $this->provider,
            $this->environment,
            $key,
        ));
    }
}
