<?php

declare(strict_types=1);

namespace Vpos\Payment;

use DateTimeImmutable;
use InvalidArgumentException;
use Vpos\Enum\Currency;

/** Payment state retained between initiation and completion. */
final readonly class Pending
{
    /**
     * Associate an order with its provider and expected amount.
     *
     * @param array<string, scalar|null> $context
     * @throws InvalidArgumentException If the provider or order is empty.
     */
    public function __construct(
        public string $provider,
        public string $order,
        public Money $amount,
        public bool $capture = true,
        public ?string $reference = null,
        public ?DateTimeImmutable $expires = null,
        public array $context = [],
    ) {
        if ($provider === '') {
            throw new InvalidArgumentException('Sağlayıcı adı boş olamaz.');
        }

        if ($order === '') {
            throw new InvalidArgumentException('Sipariş numarası boş olamaz.');
        }
    }

    /**
     * Export the payment state for storage.
     *
     * @return array{
     *     provider: string,
     *     order: string,
     *     amount: int,
     *     currency: string,
     *     capture: bool,
     *     reference: ?string,
     *     expires: ?string,
     *     context: array<string, scalar|null>
     * }
     */
    public function array(): array
    {
        return [
            'provider' => $this->provider,
            'order' => $this->order,
            'amount' => $this->amount->amount,
            'currency' => $this->amount->currency->value,
            'capture' => $this->capture,
            'reference' => $this->reference,
            'expires' => $this->expires?->format(DateTimeImmutable::ATOM),
            'context' => $this->context,
        ];
    }

    /**
     * Restore payment state from a persisted record.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException If required state is missing or malformed.
     */
    public static function from(array $data): self
    {
        if (
            !isset($data['provider'], $data['order'], $data['amount'], $data['currency'])
            || !is_string($data['provider'])
            || !is_string($data['order'])
            || !is_int($data['amount'])
            || !is_string($data['currency'])
        ) {
            throw new InvalidArgumentException('Geçersiz Pending verisi.');
        }

        $currency = Currency::from($data['currency']);
        $expires = isset($data['expires']) && is_string($data['expires'])
            ? new DateTimeImmutable($data['expires'])
            : null;

        /** @var array<string, scalar|null> $context */
        $context = [];
        if (isset($data['context']) && is_array($data['context'])) {
            foreach ($data['context'] as $key => $value) {
                if (is_string($key) && (is_scalar($value) || $value === null)) {
                    $context[$key] = $value;
                }
            }
        }

        return new self(
            provider: $data['provider'],
            order: $data['order'],
            amount: Money::minor($data['amount'], $currency),
            capture: isset($data['capture']) ? (bool) $data['capture'] : true,
            reference: isset($data['reference']) && is_string($data['reference']) ? $data['reference'] : null,
            expires: $expires,
            context: $context,
        );
    }
}
