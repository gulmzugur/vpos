<?php

declare(strict_types=1);

namespace Vpos\Payment;

use InvalidArgumentException;

/** Order details and options for starting a payment. */
final readonly class Request
{
    /**
     * Validate the order, amount and installment count.
     *
     * @param array<string, mixed> $meta
     * @throws InvalidArgumentException If the order, amount or installment count is invalid.
     */
    public function __construct(
        public string $order,
        public Money $amount,
        public ?Card $card = null,
        public int $installments = 1,
        public ?string $redirect = null,
        public ?string $cancel = null,
        public bool $secure = true,
        public bool $capture = true,
        public bool $hosted = false,
        public ?string $ip = null,
        public ?string $email = null,
        public ?string $name = null,
        public ?string $phone = null,
        public ?string $description = null,
        public ?string $account = null,
        public ?string $token = null,
        public string $locale = 'tr',
        public array $meta = [],
    ) {
        if (trim($order) === '') {
            throw new InvalidArgumentException('Sipariş numarası boş olamaz.');
        }

        if (!$amount->positive()) {
            throw new InvalidArgumentException('Ödeme tutarı sıfırdan büyük olmalıdır.');
        }

        if ($installments < 1) {
            throw new InvalidArgumentException('Taksit sayısı en az 1 olmalıdır.');
        }
    }
}
