<?php

declare(strict_types=1);

namespace Vpos\Driver;

use Vpos\Config\Manifest;
use Vpos\Contract;
use Vpos\Enum\Capability;
use Vpos\Enum\Code;
use Vpos\Enum\Currency;
use Vpos\Enum\Status;
use Vpos\Payment\Action;
use Vpos\Payment\Error;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;
use Vpos\Support\Sign;

/** Simulates provider responses without making network requests. */
final class Fake implements
    Contract\Driver,
    Contract\Payment\Complete,
    Contract\Payment\Confirm,
    Contract\Payment\Query,
    Contract\Payment\Cancel,
    Contract\Payment\Refund,
    Contract\Payment\Capture
{
    private const string KEY = 'vpos-fake-signing-key';

    /** @var list<Result> */
    private array $queued = [];

    /** @var list<array<string, mixed>> */
    private array $recorded = [];

    /** @var array<string, Result> */
    private array $orders = [];

    /** @var array<string, bool> */
    private array $completed = [];

    /** Keep the registered provider ID when simulating a driver. */
    public function __construct(public readonly string $provider = 'fake')
    {
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'fake',
            fields: [],
            capabilities: [
                Capability::THREEDS,
                Capability::NONSECURE,
                Capability::PREAUTH,
                Capability::CAPTURE,
                Capability::CANCEL,
                Capability::REFUND,
                Capability::PARTIAL,
                Capability::QUERY,
                Capability::MANUAL,
            ],
            currencies: Currency::cases(),
        );
    }

    /** Schedule simulated results in the order supplied. */
    public function queue(Result ...$results): self
    {
        foreach ($results as $result) {
            $this->queued[] = $result;
        }

        return $this;
    }

    /**
     * Return the operations received by the fake driver.
     *
     * @return list<array<string, mixed>>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    /**
     * Generate a signed callback for a simulated payment.
     *
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    public static function sign(Pending $pending, array $fields = []): array
    {
        $payload = $fields + [
            'order' => $pending->order,
            'amount' => (string) $pending->amount->amount,
            'currency' => $pending->amount->currency->value,
            'authentication' => '1',
            'code' => '00',
        ];
        $payload['signature'] = self::signature($payload);

        return $payload;
    }

    /**
     * @deprecated sign()
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    public static function signCallback(Pending $pending, array $fields = []): array
    {
        $payload = array_merge([
            'orderId' => $pending->order,
            'amount' => (string) $pending->amount->amount,
            'currency' => $pending->amount->currency->value,
            'mdStatus' => '1',
            'responseCode' => '00',
        ], $fields);

        $payload['signature'] = self::signature($payload);

        return $payload;
    }

    /** Simulate a payment or consume the next queued result. */
    public function pay(Request $request): Result
    {
        $this->recorded[] = [
            'operation' => 'pay',
            'order' => $request->order,
            'amount' => $request->amount->amount,
            'currency' => $request->amount->currency->value,
            'secure' => $request->secure,
            'capture' => $request->capture,
            'installments' => $request->installments,
            'card' => ['last' => $request->card?->last()],
        ];

        if ($this->queued !== []) {
            $result = array_shift($this->queued);
            $this->orders[$request->order] = $result;

            return $result;
        }

        if ($request->secure) {
            $pending = new Pending(
                provider: $this->provider,
                order: $request->order,
                amount: $request->amount,
                capture: $request->capture,
                context: ['installments' => $request->installments],
            );

            $action = Action::post('https://fake.vpos.test/3d', [
                'order' => $request->order,
                'amount' => (string) $request->amount->amount,
                'currency' => $request->amount->currency->value,
                'redirect' => (string) ($request->redirect ?? ''),
            ]);

            $result = new Result(
                status: Status::ACTION,
                order: $request->order,
                amount: $request->amount,
                pending: $pending,
                action: $action,
            );
            $this->orders[$request->order] = $result;

            return $result;
        }

        $status = $request->capture ? Status::PAID : Status::AUTHORIZED;
        $result = new Result(
            status: $status,
            order: $request->order,
            amount: $request->amount,
            transaction: 'FAKE-TX-' . $request->order,
            auth: '000000',
        );
        $this->orders[$request->order] = $result;

        return $result;
    }

    /**
     * Verify a simulated callback and prevent duplicate completion.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        $this->recorded[] = [
            'operation' => 'complete',
            'order' => $pending->order,
        ];

        if ($this->queued !== []) {
            $result = array_shift($this->queued);
            $this->orders[$pending->order] = $result;

            return $result;
        }

        if (isset($this->completed[$pending->order])) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::HONOR,
                    remote: 'DUPLICATE',
                    detail: 'Duplicate callback',
                    message: 'Bu ödeme yanıtı daha önce işlendi.',
                    retry: false,
                ),
            );
        }

        $signature = isset($callback['signature']) && is_string($callback['signature']) ? $callback['signature'] : '';
        $normalized = [];
        foreach ($callback as $k => $v) {
            if ($k !== 'signature' && is_scalar($v)) {
                $normalized[$k] = (string) $v;
            }
        }

        if (!Sign::equals(self::signature($normalized), $signature)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'BAD_SIGNATURE',
                    detail: 'Invalid callback signature',
                ),
            );
        }

        $order = $normalized['order'] ?? $normalized['orderId'] ?? '';
        $received = $normalized['amount'] ?? '';
        $currency = $normalized['currency'] ?? '';

        if (
            $order !== $pending->order
            || $received !== (string) $pending->amount->amount
            || $currency !== $pending->amount->currency->value
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'MISMATCH',
                    detail: 'Order, amount, or currency mismatch',
                ),
            );
        }

        $authentication = $normalized['authentication'] ?? $normalized['mdStatus'] ?? '';
        if ($authentication !== '1') {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication,
                    detail: '3D authentication failed',
                ),
            );
        }

        $code = $normalized['code'] ?? $normalized['responseCode'] ?? '';
        if ($code === 'TIMEOUT') {
            return new Result(
                status: Status::UNKNOWN,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::UNAVAILABLE,
                    remote: 'TIMEOUT',
                    detail: 'Gateway timeout',
                ),
            );
        }

        if ($code !== '00') {
            $mapped = match ($code) {
                '51' => Code::FUNDS,
                '54' => Code::EXPIRED,
                '14' => Code::INVALID,
                '57' => Code::DENIED,
                '05' => Code::HONOR,
                '41', '43' => Code::STOLEN,
                '91', '96' => Code::UNAVAILABLE,
                default => Code::UNMAPPED,
            };

            return new Result(
                status: Status::DECLINED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: $mapped,
                    remote: $code,
                    detail: $normalized['message'] ?? $normalized['responseMessage'] ?? 'Declined',
                ),
            );
        }

        $this->completed[$pending->order] = true;
        $status = $pending->capture ? Status::PAID : Status::AUTHORIZED;
        $result = new Result(
            status: $status,
            order: $pending->order,
            amount: $pending->amount,
            transaction: 'FAKE-TX-' . $pending->order,
            auth: '000000',
        );
        $this->orders[$pending->order] = $result;

        return $result;
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $this->recorded[] = ['operation' => 'query', 'order' => $orderId];

        if ($this->queued !== []) {
            return array_shift($this->queued);
        }

        return $this->orders[$orderId] ?? new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            error: new Error(code: Code::UNMAPPED, detail: 'Order not found'),
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $this->recorded[] = ['operation' => 'cancel', 'order' => $orderId, 'amount' => $amount?->amount, 'reference' => $reference];

        if ($this->queued !== []) {
            return array_shift($this->queued);
        }

        $result = new Result(status: Status::CANCELLED, order: $orderId, amount: $amount, reference: $reference);
        $this->orders[$orderId] = $result;

        return $result;
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $this->recorded[] = ['operation' => 'refund', 'order' => $orderId, 'amount' => $amount->amount, 'reference' => $reference];

        if ($this->queued !== []) {
            return array_shift($this->queued);
        }

        $result = new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, reference: $reference);
        $this->orders[$orderId] = $result;

        return $result;
    }

    /** Collect all or part of an authorized amount. */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $this->recorded[] = ['operation' => 'capture', 'order' => $orderId, 'amount' => $amount?->amount, 'reference' => $reference];

        if ($this->queued !== []) {
            return array_shift($this->queued);
        }

        $result = new Result(status: Status::PAID, order: $orderId, amount: $amount, reference: $reference);
        $this->orders[$orderId] = $result;

        return $result;
    }

    /** Compare the received amount with the pending transfer. */
    public function confirm(Pending $pending, Money $received): Result
    {
        $this->recorded[] = [
            'operation' => 'confirm',
            'order' => $pending->order,
            'received' => $received->amount,
        ];

        if ($this->queued !== []) {
            return array_shift($this->queued);
        }

        if (!$pending->amount->equals($received)) {
            return new Result(
                status: Status::PENDING,
                order: $pending->order,
                amount: $received,
                pending: $pending,
                error: new Error(
                    code: Code::HONOR,
                    remote: 'AMOUNT_MISMATCH',
                    detail: 'Received amount does not match expected amount',
                    message: 'Alınan tutar beklenen tutarla eşleşmiyor; elle inceleme gerekir.',
                    retry: false,
                ),
            );
        }

        $result = new Result(
            status: Status::PAID,
            order: $pending->order,
            amount: $received,
            reference: $pending->reference,
        );
        $this->orders[$pending->order] = $result;

        return $result;
    }

    /**
     * Sign the sorted callback fields.
     *
     * @param array<string, string> $fields
     */
    private static function signature(array $fields): string
    {
        ksort($fields);
        $parts = [];
        foreach ($fields as $key => $value) {
            $parts[] = $key . '=' . $value;
        }

        return Sign::hmacSha256Hex(implode('&', $parts), self::KEY);
    }

    /**
     * @deprecated queue()
     */
    public function willReturn(Result ...$results): self
    {
        return $this->queue(...$results);
    }
}
