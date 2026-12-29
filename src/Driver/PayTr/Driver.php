<?php

declare(strict_types=1);

namespace Vpos\Driver\PayTr;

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
 * Processes payments through PayTR.
 *
 * @phpstan-import-type Settings from Provider
 */
final class Driver implements
    Contract\Driver,
    Contract\Payment\Complete,
    Contract\Payment\Query,
    Contract\Payment\Refund,
    Contract\Payment\Webhook
{
    private readonly string $merchant;
    private readonly string $key;
    private readonly string $salt;
    private readonly string $test;
    private readonly string $api;
    private readonly string $secure;
    private readonly string $iframe;

    /** @var array<string, true> */
    private array $completed = [];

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
        $this->merchant = $settings->string('merchant.id');
        $this->key = $settings->string('merchant.key');
        $this->salt = $settings->string('merchant.salt');
        $this->test = $sandbox ? '1' : '0';

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
        $this->secure = $endpoints->require('3d');
        $this->iframe = rtrim($endpoints->optional('hosted') ?? ($this->api . '/odeme/guvenli'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'paytr',
            fields: [
                new Field('merchantId', 'Mağaza No (merchant_id)', required: true, path: 'merchant.id'),
                new Field('merchantKey', 'Mağaza Parolası (merchant_key)', required: true, secret: true, path: 'merchant.key'),
                new Field('merchantSalt', 'Mağaza Gizli Anahtarı (merchant_salt)', required: true, secret: true, path: 'merchant.salt'),
            ],
            capabilities: [
                Capability::THREEDS,
                Capability::HOSTED,
                Capability::NONSECURE,
                Capability::REFUND,
                Capability::PARTIAL,
                Capability::QUERY,
                Capability::WEBHOOK,
            ],
            currencies: [
                Currency::TRY,
                Currency::USD,
                Currency::EUR,
                Currency::GBP,
                Currency::RUB,
            ],
        );
    }

    /**
     * Prepare a direct payment form or hosted checkout.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function pay(Request $request): Result
    {
        if ($request->hosted) {
            return $this->iframe($request);
        }

        if ($request->card === null) {
            throw new Config('PayTR Direct API ödeme için kart bilgisi zorunludur.');
        }

        $currency = self::currency($request->amount->currency);
        $ip = $request->ip ?? '127.0.0.1';
        $email = $request->email ?? 'musteri@example.com';
        $installment = $request->installments > 1 ? (string) $request->installments : '0';
        $amount = $request->amount->format();
        $non3d = $request->secure ? '0' : '1';

        $token = Signer::token(
            $this->merchant
            . $ip
            . $request->order
            . $email
            . $amount
            . 'card'
            . $installment
            . $currency
            . $this->test
            . $non3d,
            $this->salt,
            $this->key,
        );

        $basket = json_encode([
            [$request->description ?? ('Sipariş ' . $request->order), $amount, 1],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $fields = [
            'merchant_id' => $this->merchant,
            'user_ip' => $ip,
            'merchant_oid' => $request->order,
            'email' => $email,
            'payment_type' => 'card',
            'payment_amount' => $amount,
            'currency' => $currency,
            'test_mode' => $this->test,
            'non_3d' => $non3d,
            'installment_count' => $installment,
            'client_lang' => strtolower($request->locale) === 'en' ? 'en' : 'tr',
            'cc_owner' => $request->card->holder,
            'card_number' => $request->card->number,
            'expiry_month' => $request->card->mm(),
            'expiry_year' => $request->card->yy(),
            'cvv' => $request->card->cvv,
            'user_name' => $request->name ?? 'Musteri',
            'user_address' => 'Istanbul',
            'user_phone' => $request->phone ?? '05000000000',
            'user_basket' => $basket,
            'merchant_ok_url' => $request->redirect ?? '',
            'merchant_fail_url' => $request->cancel ?? ($request->redirect ?? ''),
            'paytr_token' => $token,
        ];

        if (!$request->secure) {
            $data = $this->form($this->secure, $fields, $request->order, $request->amount);
            if ($data instanceof Result) {
                return $data;
            }

            if (self::text($data, 'status') === 'success') {
                return new Result(
                    status: Status::PAID,
                    order: $request->order,
                    amount: $request->amount,
                    raw: $data,
                );
            }

            return new Result(
                status: Status::DECLINED,
                order: $request->order,
                amount: $request->amount,
                error: Codes::map(self::text($data, 'reason_code') ?: null, self::text($data, 'reason') ?: null),
                raw: $data,
            );
        }

        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('PayTR 3D ödeme için returnUrl zorunludur.');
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
            action: Action::post($this->secure, $fields),
        );
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        if (!Signer::verifyCallback($callback, $this->salt, $this->key)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'HASH_MISMATCH',
                    detail: 'PayTR callback hash doğrulaması başarısız.',
                ),
            );
        }

        $order = self::text($callback, 'merchant_oid');
        $total = self::text($callback, 'total_amount');
        $currency = self::text($callback, 'currency');
        $iso = self::currency($pending->amount->currency);

        if (
            $order !== $pending->order
            || $total !== (string) $pending->amount->amount
            || ($currency !== '' && strtoupper($currency) !== $iso && strtoupper($currency) !== $pending->amount->currency->value)
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'PayTR callback sipariş, tutar veya para birimi uyuşmuyor.',
                ),
            );
        }

        $status = self::text($callback, 'status');
        if ($status === 'success') {
            if (isset($this->completed[$pending->order])) {
                return new Result(
                    status: Status::FAILED,
                    order: $pending->order,
                    amount: $pending->amount,
                    error: new Error(
                        code: Code::HONOR,
                        remote: 'DUPLICATE_CALLBACK',
                        detail: 'Bu sipariş için başarı bildirimi zaten işlendi.',
                    ),
                    raw: $callback,
                );
            }

            $this->completed[$pending->order] = true;

            return new Result(
                status: Status::PAID,
                order: $pending->order,
                amount: $pending->amount,
                raw: $callback,
            );
        }

        if ($status === 'failed') {
            $code = self::text($callback, 'failed_reason_code');
            $message = self::text($callback, 'failed_reason_msg');
            $error = Codes::map($code !== '' ? $code : null, $message !== '' ? $message : null);

            return new Result(
                status: $error->code === Code::THREEDS || $error->code === Code::CONFIG
                    ? Status::FAILED
                    : Status::DECLINED,
                order: $pending->order,
                amount: $pending->amount,
                error: $error,
                raw: $callback,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $pending->order,
            amount: $pending->amount,
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan PayTR bildirim durumu.'),
            raw: $callback,
        );
    }

    /**
     * Verify and interpret a PayTR payment notification.
     *
     * @param array<string, string> $headers
     */
    public function webhook(string $payload, array $headers): Result
    {
        $parsed = [];
        parse_str($payload, $parsed);
        /** @var array<string, mixed> $parsed */

        $order = self::text($parsed, 'merchant_oid');
        if (!Signer::verifyCallback($parsed, $this->salt, $this->key)) {
            return new Result(
                status: Status::FAILED,
                order: $order !== '' ? $order : 'unknown',
                error: new Error(code: Code::SIGNATURE, remote: 'HASH_MISMATCH'),
            );
        }

        $status = self::text($parsed, 'status');
        if ($status === 'success') {
            return new Result(status: Status::PAID, order: $order, raw: $parsed);
        }

        $error = Codes::map(self::text($parsed, 'failed_reason_code') ?: null, self::text($parsed, 'failed_reason_msg') ?: null);

        return new Result(status: Status::DECLINED, order: $order, error: $error, raw: $parsed);
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $token = Signer::token($this->merchant . $orderId, $this->salt, $this->key);
        $data = $this->form($this->api . '/odeme/durum-sorgu', [
            'merchant_id' => $this->merchant,
            'merchant_oid' => $orderId,
            'paytr_token' => $token,
        ], $orderId);

        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'status') !== 'success') {
            return new Result(
                status: Status::UNKNOWN,
                order: $orderId,
                error: new Error(code: Code::UNMAPPED, detail: self::text($data, 'err_msg') ?: null),
                raw: $data,
            );
        }

        return new Result(status: Status::PAID, order: $orderId, raw: $data);
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $returned = $amount->format();
        $token = Signer::token($this->merchant . $orderId . $returned, $this->salt, $this->key);

        $data = $this->form($this->api . '/odeme/iade', [
            'merchant_id' => $this->merchant,
            'merchant_oid' => $orderId,
            'return_amount' => $returned,
            'paytr_token' => $token,
        ], $orderId, $amount);

        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'status') === 'success') {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, raw: $data);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($data, 'err_no') ?: null, self::text($data, 'err_msg') ?: null),
            raw: $data,
        );
    }

    /**
     * Request a token for the hosted checkout frame.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    private function iframe(Request $request): Result
    {
        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('PayTR iFrame için returnUrl zorunludur.');
        }

        $currency = self::currency($request->amount->currency);
        $ip = $request->ip ?? '127.0.0.1';
        $email = $request->email ?? 'musteri@example.com';
        $amount = (string) $request->amount->amount;
        $basket = base64_encode(json_encode([
            [$request->description ?? ('Sipariş ' . $request->order), $request->amount->format(), 1],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $single = $request->installments <= 1 ? '1' : '0';
        $limit = $request->installments > 1 ? (string) $request->installments : '0';

        $signature = Signer::token(
            $this->merchant
            . $ip
            . $request->order
            . $email
            . $amount
            . $basket
            . $single
            . $limit
            . $currency
            . $this->test,
            $this->salt,
            $this->key,
        );

        $data = $this->form($this->api . '/odeme/api/get-token', [
            'merchant_id' => $this->merchant,
            'user_ip' => $ip,
            'merchant_oid' => $request->order,
            'email' => $email,
            'payment_amount' => $amount,
            'paytr_token' => $signature,
            'user_basket' => $basket,
            'no_installment' => $single,
            'max_installment' => $limit,
            'user_name' => $request->name ?? 'Musteri',
            'user_address' => 'Istanbul',
            'user_phone' => $request->phone ?? '05000000000',
            'merchant_ok_url' => $request->redirect,
            'merchant_fail_url' => $request->cancel ?? $request->redirect,
            'currency' => $currency,
            'test_mode' => $this->test,
        ], $request->order, $request->amount);

        if ($data instanceof Result) {
            return $data;
        }

        $token = self::text($data, 'token');
        if (self::text($data, 'status') !== 'success' || $token === '') {
            return new Result(
                status: Status::FAILED,
                order: $request->order,
                amount: $request->amount,
                error: new Error(
                    code: Code::CONFIG,
                    detail: self::text($data, 'reason') ?: 'PayTR iFrame token alınamadı.',
                ),
                raw: $data,
            );
        }

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            reference: $token,
        );

        return new Result(
            status: Status::ACTION,
            order: $request->order,
            amount: $request->amount,
            pending: $pending,
            action: Action::redirect($this->iframe . '/' . $token),
            raw: $data,
        );
    }

    /**
     * Submit form fields and parse the provider response.
     *
     * @param array<string, string> $params
     * @return array<string, mixed>|Result
     */
    private function form(string $url, array $params, string $order, ?Money $amount = null): array|Result
    {
        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $url,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
                body: http_build_query($params),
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'PayTR JSON yanıtı ayrıştırılamadı.'),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'PayTR yanıtı geçersiz.'),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** Format the currency for the provider. */
    private static function currency(Currency $currency): string
    {
        return $currency === Currency::TRY ? 'TL' : $currency->value;
    }

    /**
     * Read a scalar response field as text.
     *
     * @param array<string, mixed> $data
     */
    private static function text(array $data, string $key): string
    {
        return isset($data[$key]) && is_scalar($data[$key]) ? trim((string) $data[$key]) : '';
    }
}
