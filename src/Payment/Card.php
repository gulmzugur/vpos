<?php

declare(strict_types=1);

namespace Vpos\Payment;

use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use Vpos\Enum\Scheme;
use Vpos\Support\Mask;

/** Card details for a single payment. Serialization is blocked. */
final readonly class Card implements JsonSerializable
{
    public string $number;
    public int $month;
    public int $year;
    public string $cvv;
    public string $holder;

    /**
     * Normalize the card number and validate expiry and CVV formats.
     *
     * @throws InvalidArgumentException If the card details are malformed.
     */
    public function __construct(
        #[\SensitiveParameter] string $number,
        int $month,
        int $year,
        #[\SensitiveParameter] string $cvv,
        string $holder = '',
    ) {
        $digits = preg_replace('/[\s-]+/', '', $number);

        if ($digits === null || !preg_match('/^\d{13,19}$/', $digits)) {
            throw new InvalidArgumentException('Kart numarası 13 ile 19 hane arasında rakamlardan oluşmalıdır.');
        }

        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('Son kullanma ayı 1 ile 12 arasında olmalıdır.');
        }

        $year = $year < 100 ? 2000 + $year : $year;

        if ($year < 2000 || $year > 2099) {
            throw new InvalidArgumentException('Geçersiz son kullanma yılı.');
        }

        $cvv = trim($cvv);

        if (!preg_match('/^\d{3,4}$/', $cvv)) {
            throw new InvalidArgumentException('CVV 3 veya 4 haneli rakamlardan oluşmalıdır.');
        }

        $this->number = $digits;
        $this->month = $month;
        $this->year = $year;
        $this->cvv = $cvv;
        $this->holder = trim($holder);
    }

    /** Return the leading six to eight digits. */
    public function bin(int $length = 6): string
    {
        return substr($this->number, 0, max(6, min(8, $length)));
    }

    /** Return the last four digits. */
    public function last(): string
    {
        return substr($this->number, -4);
    }

    /** Mask the middle digits of the card number. */
    public function masked(): string
    {
        return Mask::pan($this->number);
    }

    /** Format the expiry month as two digits. */
    public function mm(): string
    {
        return str_pad((string) $this->month, 2, '0', STR_PAD_LEFT);
    }

    /** Format the expiry year as two digits. */
    public function yy(): string
    {
        return substr((string) $this->year, -2);
    }

    /** Identify the card network by number prefix. */
    public function scheme(): Scheme
    {
        $n = $this->number;

        if (str_starts_with($n, '9792')) {
            return Scheme::TROY;
        }

        if (str_starts_with($n, '4')) {
            return Scheme::VISA;
        }

        $two = (int) substr($n, 0, 2);
        $four = (int) substr($n, 0, 4);
        $six = (int) substr($n, 0, 6);

        if (($two >= 51 && $two <= 55) || ($six >= 222100 && $six <= 272099)) {
            return Scheme::MASTERCARD;
        }

        if ($two === 34 || $two === 37) {
            return Scheme::AMEX;
        }

        if ($four >= 3528 && $four <= 3589) {
            return Scheme::JCB;
        }

        if ($two === 36 || $two === 38 || ($four >= 3000 && $four <= 3059)) {
            return Scheme::DINERS;
        }

        if (str_starts_with($n, '62')) {
            return Scheme::UNIONPAY;
        }

        if (str_starts_with($n, '6011') || str_starts_with($n, '65') || ($six >= 622126 && $six <= 622925) || ($two >= 64 && $two <= 64)) {
            return Scheme::DISCOVER;
        }

        return Scheme::UNKNOWN;
    }

    /** Check the card number against the Luhn checksum. */
    public function luhn(): bool
    {
        $sum = 0;
        $alt = false;

        for ($i = strlen($this->number) - 1; $i >= 0; $i--) {
            $digit = (int) $this->number[$i];

            if ($alt) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $alt = !$alt;
        }

        return $sum % 10 === 0;
    }

    /**
     * Hide the card number and CVV in debug output.
     *
     * @return array{number: string, cvv: string, scheme: string}
     */
    public function __debugInfo(): array
    {
        return [
            'number' => $this->masked(),
            'cvv' => '***',
            'scheme' => $this->scheme()->value,
        ];
    }

    /**
     * Block serialization of sensitive card data.
     *
     * @throws LogicException Always.
     */
    public function __serialize(): never
    {
        throw new LogicException('Kart verisi serileştirilemez ve saklanamaz.');
    }

    /**
     * @deprecated luhn()
     */
    public function isValidLuhn(): bool
    {
        return $this->luhn();
    }

    /**
     * Expose only the masked number and card scheme in JSON.
     *
     * @return array{number: string, scheme: string}
     */
    public function jsonSerialize(): array
    {
        return ['number' => $this->masked(), 'scheme' => $this->scheme()->value];
    }
}
