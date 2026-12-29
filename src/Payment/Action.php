<?php

declare(strict_types=1);

namespace Vpos\Payment;

use InvalidArgumentException;
use JsonSerializable;
use Vpos\Http\Url;

/** Browser navigation or HTML required to continue a payment. */
final readonly class Action implements JsonSerializable
{
    /**
     * Validate the browser method and required content.
     *
     * @param array<string, string> $fields
     * @throws InvalidArgumentException If the action lacks required content or uses an unknown method.
     */
    public function __construct(
        public string $method,
        public ?string $url = null,
        public array $fields = [],
        public ?string $html = null,
    ) {
        $normalized = strtoupper($method);
        if (!in_array($normalized, ['POST', 'GET', 'HTML'], true)) {
            throw new InvalidArgumentException(sprintf('Desteklenmeyen yönlendirme yöntemi: "%s".', $method));
        }

        if ($normalized !== 'HTML') {
            Url::validate($url ?? '');
        }

        if ($normalized === 'HTML' && ($html === null || $html === '')) {
            throw new InvalidArgumentException('Ham HTML içeriği boş olamaz.');
        }
    }

    /**
     * Create an auto-submitting payment form.
     *
     * @param array<string, string> $fields
     */
    public static function post(string $url, array $fields): self
    {
        return new self('POST', $url, $fields);
    }

    /** Create a browser redirect to the supplied URL. */
    public static function redirect(string $url): self
    {
        return new self('GET', $url);
    }

    /** Wrap the provider's original HTML document. */
    public static function html(string $html): self
    {
        return new self('HTML', html: $html);
    }

    /** Render the browser action as an HTML document. */
    public function render(): string
    {
        if (strtoupper($this->method) === 'HTML') {
            return (string) $this->html;
        }

        $url = htmlspecialchars((string) $this->url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if (strtoupper($this->method) === 'GET') {
            return sprintf(
                '<!DOCTYPE html><html lang="tr"><head><meta charset="utf-8"><meta http-equiv="refresh" content="0;url=%1$s"><title>Yönlendiriliyor</title></head><body><script>window.location.replace(%2$s);</script><noscript><a href="%1$s">Devam etmek için tıklayın</a></noscript></body></html>',
                $url,
                json_encode((string) $this->url, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            );
        }

        $inputs = '';
        foreach ($this->fields as $name => $value) {
            $inputs .= sprintf(
                '<input type="hidden" name="%s" value="%s">',
                htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            );
        }

        return sprintf(
            '<!DOCTYPE html><html lang="tr"><head><meta charset="utf-8"><title>3D Güvenli Ödeme</title></head><body><form id="vpos-3d-form" method="POST" action="%s">%s<noscript><button type="submit">Devam Et</button></noscript></form><script>document.getElementById("vpos-3d-form").submit();</script></body></html>',
            $url,
            $inputs,
        );
    }

    /** @return array{method: string} */
    public function __debugInfo(): array
    {
        return ['method' => $this->method];
    }

    /** @return array{method: string} */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }
}
