<?php

declare(strict_types=1);

namespace Vpos\Enum;

/** Normalized payment errors with customer messages and retry guidance. */
enum Code: string
{
    case FUNDS = 'funds';
    case EXPIRED = 'expired';
    case INVALID = 'invalid';
    case DENIED = 'denied';
    case HONOR = 'honor';
    case STOLEN = 'stolen';
    case UNAVAILABLE = 'unavailable';
    case THREEDS = 'threeds';
    case SIGNATURE = 'signature';
    case CONFIG = 'config';
    case UNMAPPED = 'unmapped';

    /** Return the customer-facing error message. */
    public function message(): string
    {
        return match ($this) {
            self::FUNDS => 'Kart bakiyesi veya limiti yetersiz.',
            self::EXPIRED => 'Kartın son kullanma tarihi geçmiş.',
            self::INVALID => 'Kart bilgileri geçersiz.',
            self::DENIED => 'Kartınız bu işlem için yetkili değil.',
            self::HONOR => 'İşlem banka tarafından onaylanmadı.',
            self::STOLEN => 'İşlem onaylanmadı. Lütfen bankanızla iletişime geçin.',
            self::UNAVAILABLE => 'Banka sistemine şu anda ulaşılamıyor. Lütfen tekrar denemeden önce sipariş durumunu kontrol edin.',
            self::THREEDS => '3D Secure doğrulaması başarısız oldu.',
            self::SIGNATURE => 'Ödeme yanıtı güvenlik doğrulamasından geçemedi.',
            self::CONFIG => 'Ödeme sağlayıcısı yapılandırması hatalı.',
            self::UNMAPPED => 'Ödeme işlemi tamamlanamadı.',
        };
    }

    /** Indicate whether another attempt may be appropriate. */
    public function retry(): bool
    {
        return match ($this) {
            self::FUNDS,
            self::EXPIRED,
            self::INVALID,
            self::THREEDS => true,
            self::DENIED,
            self::HONOR,
            self::STOLEN,
            self::UNAVAILABLE,
            self::SIGNATURE,
            self::CONFIG,
            self::UNMAPPED => false,
        };
    }
}
