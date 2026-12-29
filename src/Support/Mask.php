<?php

declare(strict_types=1);

namespace Vpos\Support;

/** Redacts card details and secrets in diagnostic data. */
final class Mask
{
    private const array NUMBERS = [
        'pan',
        'cardnumber',
        'cardno',
        'ccno',
        'number',
        'kkno',
    ];

    private const array SECRETS = [
        'cvv',
        'cv2',
        'cvc',
        'cvc2',
        'cid',
        'securitycode',
        'password',
        'passwd',
        'pass',
        'key',
        'salt',
        'secret',
        'authorization',
        'cardcvv2',
        'cvv2',
        'cvv2val',
        'storekey',
        'secretkey',
        'apikey',
        'provpassword',
        'enckey',
        'token',
        'cardtoken',
        'carduserkey',
        'accesstoken',
        'refreshtoken',
        'clientsecret',
        'xapikey',
        'paytrtoken',
        'merchantpassword',
        'cardcvv',
        'cardcvc',
        'cardsecuritycode',
        'merchantkey',
        'merchantsalt',
    ];

    /** Hide the middle digits of a card number. */
    public static function pan(string $pan): string
    {
        $digits = preg_replace('/\D+/', '', $pan) ?? '';
        $length = strlen($digits);

        if ($length < 13) {
            return str_repeat('*', max(4, $length));
        }

        $mask = str_repeat('*', $length - 10);

        return substr($digits, 0, 6) . $mask . substr($digits, -4);
    }

    /**
     * Redact sensitive fields recursively.
     *
     * @param array<int|string, mixed> $data
     * @return array<int|string, mixed>
     */
    public static function array(array $data): array
    {
        $masked = [];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $masked[$key] = self::array($value);
                continue;
            }

            if (is_string($key)) {
                $normalized = strtolower(str_replace(['-', '_', '.'], '', $key));
                if (in_array($normalized, self::SECRETS, true)) {
                    $masked[$key] = '***';
                    continue;
                }

                if (in_array($normalized, self::NUMBERS, true) && (is_string($value) || is_int($value))) {
                    $masked[$key] = self::pan((string) $value);
                    continue;
                }
            }

            if (is_string($value)) {
                $masked[$key] = self::text($value);
                continue;
            }

            $masked[$key] = $value;
        }

        return $masked;
    }

    /** Mask card numbers and sensitive XML values. */
    public static function text(string $text): string
    {
        $text = preg_replace(
            '/(<(?:Cvv2Val|Cv2|Cvv|Cvc|CVV|CVC|Password|StoreKey|ProvPassword)[^>]*>)(.*?)(<\/(?:Cvv2Val|Cv2|Cvv|Cvc|CVV|CVC|Password|StoreKey|ProvPassword)>)/is',
            '$1***$3',
            $text,
        ) ?? $text;

        return preg_replace_callback(
            '/(?<!\d)\d(?:[ -]?\d){12,18}(?!\d)/',
            static fn (array $match): string => self::pan($match[0]),
            $text,
        ) ?? $text;
    }

    /**
     * @deprecated pan()
     */
    public static function maskPan(string $pan): string
    {
        return self::pan($pan);
    }

    /**
     * @deprecated array()
     * @param array<int|string, mixed> $data
     * @return array<int|string, mixed>
     */
    public static function maskArray(array $data): array
    {
        return self::array($data);
    }

    /**
     * @deprecated text()
     */
    public static function maskText(string $text): string
    {
        return self::text($text);
    }
}
