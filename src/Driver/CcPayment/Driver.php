<?php

declare(strict_types=1);

namespace Vpos\Driver\CcPayment;

use InvalidArgumentException;
use JsonException;
use Vpos\Config\Credentials;
use Vpos\Config\Endpoints;
use Vpos\Config\Field;
use Vpos\Config\Manifest;
use Vpos\Contract;
use Vpos\Contract\Transport;
use Vpos\Driver\Provider;
use Vpos\Enum\Capability;
use Vpos\Enum\Code;
use Vpos\Enum\Currency;
use Vpos\Enum\Status;
use Vpos\Failure\Config;
use Vpos\Failure\Transport as Network;
use Vpos\Http;
use Vpos\Payment\Action;
use Vpos\Payment\Error;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;

/**
 * Processes payments through CCPayment.
 *
 * @phpstan-import-type Settings from Provider
 */
final class Driver implements
    Contract\Driver,
    Contract\Payment\Complete,
    Contract\Payment\Query,
    Contract\Payment\Cancel,
    Contract\Payment\Refund
{
    private readonly string $app;
    private readonly string $secret;
    private readonly string $key;
    private readonly bool $partial;
    private readonly bool $confirmation;
    private readonly string $base;

    /**
     * Validate provider settings and select the environment URLs.
     *
     * @param array<string, mixed> $credentials
     * @param Settings $definition
     * @throws Config If provider settings are incomplete or invalid.
     */
    public function __construct(
        #[\SensitiveParameter] array $credentials,
        array $definition,
        bool $sandbox,
        private readonly Transport $transport,
        private readonly string $provider,
    ) {
        $settings = new Credentials(self::manifest(), $credentials);
        $this->app = $settings->string('app.id');
        $this->secret = $settings->string('app.secret');
        $this->key = $settings->string('merchant.key');
        $this->partial = $settings->enabled('secure.partial');
        $options = $definition['options'] ?? [];
        $this->confirmation = ($options['confirmation'] ?? $options['confirmsWithPaymentStatus'] ?? true) === true;

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->base = rtrim($endpoints->require('api'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'ccpayment',
            fields: [
                new Field('appId', 'Uygulama Anahtarı (app_id)', required: true, path: 'app.id'),
                new Field('appSecret', 'Uygulama Gizli Anahtarı (app_secret)', required: true, secret: true, path: 'app.secret'),
                new Field('merchantKey', 'Üye İşyeri Anahtarı (merchant_key)', required: true, secret: true, path: 'merchant.key'),
                new Field('allowHalf3D', 'Yarım 3D (md_status 2,3,4) Kabulü', required: false, type: 'bool', default: false, path: 'secure.partial'),
            ],
            capabilities: [
                Capability::THREEDS,
                Capability::NONSECURE,
                Capability::CANCEL,
                Capability::REFUND,
                Capability::PARTIAL,
                Capability::QUERY,
            ],
            currencies: [
                Currency::TRY,
                Currency::USD,
                Currency::EUR,
                Currency::GBP,
            ],
        );
    }

    /**
     * Start a payment and return its outcome or next action.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function pay(Request $request): Result
    {
        if ($request->card === null) {
            throw new Config('CCPayment ödeme için kart bilgisi zorunludur.');
        }

        $token = $this->token($request->order, $request->amount);
        if ($token instanceof Result) {
            return $token;
        }

        $total = $request->amount->format();
        $installments = (string) $request->installments;
        $currency = $request->amount->currency->value;

        $names = explode(' ', trim($request->name ?? 'Musteri Kullanici'), 2);
        $first = $names[0] !== '' ? $names[0] : 'Musteri';
        $last = isset($names[1]) && $names[1] !== '' ? $names[1] : $first;

        $key = Signer::encrypt(
            implode('|', [$total, $installments, $currency, $this->key, $request->order]),
            $this->secret,
        );

        $payload = [
            'cc_holder_name' => $request->card->holder !== '' ? $request->card->holder : ($first . ' ' . $last),
            'cc_no' => $request->card->number,
            'expiry_month' => $request->card->mm(),
            'expiry_year' => (string) $request->card->year,
            'cvv' => $request->card->cvv,
            'currency_code' => $currency,
            'installments_number' => $installments,
            'invoice_id' => $request->order,
            'invoice_description' => $request->description ?? ($request->order . ' nolu sipariş ödemesi'),
            'name' => $first,
            'surname' => $last,
            'total' => $total,
            'merchant_key' => $this->key,
            'transaction_type' => $request->capture ? 'Auth' : 'PreAuth',
            'items' => [
                [
                    'name' => 'Tahsilat',
                    'price' => $total,
                    'quantity' => 1,
                    'description' => 'Tahsilat',
                ],
            ],
            'hash_key' => $key,
        ];

        if (!$request->secure) {
            $data = $this->json('/api/paySmart2D', $payload, $token, $request->order, $request->amount);
            if ($data instanceof Result) {
                return $data;
            }

            return $this->response($data, $request->order, $request->amount, $request->capture ? Status::PAID : Status::AUTHORIZED, check: true);
        }

        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('CCPayment 3D ödeme için returnUrl zorunludur.');
        }

        $payload['response_method'] = 'POST';
        $payload['payment_completed_by'] = 'merchant';
        $payload['ip'] = $request->ip ?? '127.0.0.1';
        $payload['return_url'] = $request->redirect;
        $payload['cancel_url'] = $request->cancel ?? $request->redirect;

        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->base . '/api/paySmart3D',
                headers: [
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/json',
                ],
                body: $body,
            ));
        } catch (Network $e) {
            if ($e->timeout || $e->sent) {
                return new Result(
                    status: Status::UNKNOWN,
                    order: $request->order,
                    amount: $request->amount,
                    error: new Error(code: Code::UNAVAILABLE, detail: $e->getMessage()),
                );
            }

            throw $e;
        }

        if (trim($response->body) === '') {
            return new Result(
                status: Status::UNKNOWN,
                order: $request->order,
                amount: $request->amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'CCPayment 3D yanıtı boş.'),
            );
        }

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
        );

        return new Result(
            status: Status::ACTION,
            order: $request->order,
            amount: $request->amount,
            pending: $pending,
            action: Action::html($response->body),
        );
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        $invoice = self::text($callback, 'invoice_id');
        $signature = self::text($callback, 'hash_key');
        $decrypted = Signer::decrypt($signature, $this->secret);

        if ($decrypted === [] || !in_array($pending->order, $decrypted, true)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'HASH_MISMATCH',
                    detail: 'CCPayment 3D callback hash_key doğrulaması başarısız.',
                ),
            );
        }

        if ($invoice !== $pending->order) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'ORDER_MISMATCH',
                    detail: 'Callback invoice_id uyuşmuyor.',
                ),
            );
        }

        $received = self::text($callback, 'amount') ?: self::text($callback, 'total');
        if ($received !== '') {
            try {
                $parsed = Money::of($received, $pending->amount->currency);
                if (!$parsed->equals($pending->amount)) {
                    return new Result(
                        status: Status::FAILED,
                        order: $pending->order,
                        amount: $pending->amount,
                        error: new Error(
                            code: Code::SIGNATURE,
                            remote: 'AMOUNT_MISMATCH',
                            detail: 'Callback tutarı Pending ile uyuşmuyor.',
                        ),
                    );
                }
            } catch (InvalidArgumentException) {
                return new Result(
                    status: Status::FAILED,
                    order: $pending->order,
                    amount: $pending->amount,
                    error: new Error(code: Code::SIGNATURE, remote: 'AMOUNT_INVALID'),
                );
            }
        }

        $currency = self::text($callback, 'currency_code');
        if ($currency !== '' && strtoupper($currency) !== $pending->amount->currency->value) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(code: Code::SIGNATURE, remote: 'CURRENCY_MISMATCH'),
            );
        }

        $authentication = self::text($callback, 'md_status');
        if (!$this->accepted($authentication)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication !== '' ? $authentication : null,
                    detail: self::text($callback, 'error') ?: 'CCPayment 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $token = $this->token($pending->order, $pending->amount);
        if ($token instanceof Result) {
            return $token;
        }

        $remote = self::text($callback, 'order_id');
        $confirmation = Signer::encrypt(
            implode('|', [$this->key, $pending->order, $remote, 'complete']),
            $this->secret,
        );

        $data = $this->json('/payment/complete', [
            'merchant_key' => $this->key,
            'invoice_id' => $pending->order,
            'order_id' => $remote,
            'status' => 'complete',
            'app_lang' => 'tr',
            'hash_key' => $confirmation,
        ], $token, $pending->order, $pending->amount);

        if ($data instanceof Result) {
            return $data;
        }

        return $this->response(
            $data,
            $pending->order,
            $pending->amount,
            $pending->capture ? Status::PAID : Status::AUTHORIZED,
            check: false,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        return $this->reverse($orderId, '0', $amount, Status::CANCELLED);
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        return $this->reverse($orderId, $amount->format(), $amount, Status::REFUNDED);
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $token = $this->token($orderId, null);
        if ($token instanceof Result) {
            return $token;
        }

        $key = Signer::encrypt($orderId . '|' . $this->key, $this->secret);

        $data = $this->json('/api/checkstatus', [
            'invoice_id' => $orderId,
            'merchant_key' => $this->key,
            'hash_key' => $key,
        ], $token, $orderId, null);

        if ($data instanceof Result) {
            return $data;
        }

        $decision = self::text($data, 'status_code');
        $explanation = self::text($data, 'status_description') ?: self::text($data, 'message');

        if ($decision === '100') {
            $state = strtolower(self::text($data, 'transaction_status'));
            $remote = self::text($data, 'order_id');
            $transaction = self::text($data, 'transaction_id') ?: $remote;
            $reference = self::text($data, 'ref_number') ?: $remote;
            $bank = self::text($data, 'bank_status_code') ?: self::text($data, 'original_bank_error_code');
            $description = self::text($data, 'bank_status_description') ?: self::text($data, 'original_bank_error_description');

            $refund = self::text($data, 'total_refunded_amount');
            $decimal = self::text($data, 'transaction_amount');

            if (in_array($state, ['completed', 'success', 'approved', 'paid'], true)) {
                $status = Status::PAID;

                if ($refund !== '' && $refund !== '0' && $refund !== '0.00' && $decimal !== '') {
                    try {
                        $refunded = Money::of($refund, Currency::TRY);
                        $money = Money::of($decimal, Currency::TRY);
                        if ($refunded->amount > 0) {
                            $status = $refunded->amount >= $money->amount
                                ? Status::REFUNDED
                                : Status::PARTIAL;
                        }
                    } catch (InvalidArgumentException) {
                        // Tutarsız alan formatı: Paid olarak bırak
                    }
                }

                return new Result(
                    status: $status,
                    order: $orderId,
                    transaction: $transaction !== '' ? $transaction : null,
                    reference: $reference !== '' ? $reference : null,
                    raw: $data,
                );
            }

            $mapped = match ($state) {
                'refunded', 'full_refund' => Status::REFUNDED,
                'partially_refunded', 'partial_refund' => Status::PARTIAL,
                'cancelled', 'canceled', 'void', 'reversed' => Status::CANCELLED,
                'pending', 'processing', 'waiting', '' => Status::PENDING,
                default => null,
            };

            if ($mapped !== null) {
                return new Result(
                    status: $mapped,
                    order: $orderId,
                    transaction: $transaction !== '' ? $transaction : null,
                    reference: $reference !== '' ? $reference : null,
                    raw: $data,
                );
            }

            return new Result(
                status: Status::DECLINED,
                order: $orderId,
                transaction: $transaction !== '' ? $transaction : null,
                error: Codes::map($bank !== '' ? $bank : $decision, $description !== '' ? $description : ($explanation !== '' ? $explanation : null)),
                raw: $data,
            );
        }

        if ($decision !== '') {
            $error = Codes::map($decision, $explanation !== '' ? $explanation : null);

            return new Result(
                status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                order: $orderId,
                error: $error,
                raw: $data,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan CCPayment sorgu yanıtı.'),
            raw: $data,
        );
    }

    /** Submit a reversal for the specified amount. */
    private function reverse(string $order, string $decimal, ?Money $amount, Status $success): Result
    {
        $token = $this->token($order, $amount);
        if ($token instanceof Result) {
            return $token;
        }

        $key = Signer::encrypt(implode('|', [$decimal, $order, $this->key]), $this->secret);

        $data = $this->json('/api/refund', [
            'invoice_id' => $order,
            'amount' => $decimal,
            'app_id' => $this->app,
            'app_secret' => $this->secret,
            'merchant_key' => $this->key,
            'hash_key' => $key,
        ], $token, $order, $amount);

        if ($data instanceof Result) {
            return $data;
        }

        return $this->response($data, $order, $amount, $success, check: false);
    }

    /** Obtain a bearer token for the operation. */
    private function token(string $order, ?Money $amount): string|Result
    {
        $data = $this->json('/api/token', [
            'app_id' => $this->app,
            'app_secret' => $this->secret,
        ], null, $order, $amount);

        if ($data instanceof Result) {
            return $data;
        }

        $status = self::text($data, 'status_code');
        $inner = isset($data['data']) && is_array($data['data']) ? $data['data'] : [];
        $token = self::text($inner, 'token');

        if ($status === '100' && $token !== '') {
            return $token;
        }

        return new Result(
            status: Status::FAILED,
            order: $order,
            amount: $amount,
            error: new Error(
                code: Code::CONFIG,
                remote: $status !== '' ? $status : null,
                detail: self::text($data, 'status_description') ?: 'CCPayment token alınamadı.',
            ),
            raw: $data,
        );
    }

    /**
     * Convert the provider response into a payment result.
     *
     * @param array<string, mixed> $data
     */
    private function response(
        array $data,
        string $order,
        ?Money $amount,
        Status $success,
        bool $check,
    ): Result {
        $status = self::text($data, 'status_code');
        $description = self::text($data, 'status_description');
        $inner = isset($data['data']) && is_array($data['data']) ? $data['data'] : [];

        if ($status === '100') {
            $confirmed = !$check
                || !$this->confirmation
                || self::text($inner, 'payment_status') === '1';

            if ($confirmed) {
                $authorization = self::text($inner, 'auth_code');
                $transaction = self::text($inner, 'order_id') ?: $authorization;

                return new Result(
                    status: $success,
                    order: $order,
                    amount: $amount,
                    transaction: $transaction !== '' ? $transaction : null,
                    auth: $authorization !== '' ? $authorization : null,
                    reference: $transaction !== '' ? $transaction : null,
                    raw: $data,
                );
            }
        }

        if ($status !== '') {
            $error = Codes::map($status, $description !== '' ? $description : null);

            return new Result(
                status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                order: $order,
                amount: $amount,
                error: $error,
                raw: $data,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $order,
            amount: $amount,
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan CCPayment yanıtı.'),
            raw: $data,
        );
    }

    /**
     * Send a JSON request and decode the provider response.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|Result
     */
    private function json(string $path, array $payload, ?string $bearer, string $order, ?Money $amount): array|Result
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($bearer !== null) {
            $headers['Authorization'] = 'Bearer ' . $bearer;
        }

        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->base . $path,
                headers: $headers,
                body: $body,
            ));
        } catch (Network $e) {
            if ($e->timeout || $e->sent) {
                return new Result(
                    status: Status::UNKNOWN,
                    order: $order,
                    amount: $amount,
                    error: new Error(code: Code::UNAVAILABLE, detail: $e->getMessage()),
                );
            }

            throw $e;
        }

        try {
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(
                    code: Code::UNAVAILABLE,
                    remote: (string) $response->status,
                    detail: 'CCPayment JSON yanıtı ayrıştırılamadı.',
                ),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'CCPayment yanıtı geçersiz.'),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** Check whether the authentication status meets the configured policy. */
    private function accepted(string $authentication): bool
    {
        if ($authentication === '1') {
            return true;
        }

        return $this->partial && in_array($authentication, ['2', '3', '4'], true);
    }

    /**
     * Read a scalar response field as text.
     *
     * @param array<array-key, mixed> $data
     */
    private static function text(array $data, string $key): string
    {
        return isset($data[$key]) && is_scalar($data[$key]) ? trim((string) $data[$key]) : '';
    }
}
