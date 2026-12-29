<?php

declare(strict_types=1);

namespace Vpos\Driver\Ahlpay;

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
use Vpos\Payment\Installment;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;

/**
 * Processes payments through Ahlpay.
 *
 * @phpstan-import-type Settings from Provider
 */
final class Driver implements
    Contract\Driver,
    Contract\Payment\Complete,
    Contract\Payment\Query,
    Contract\Payment\Cancel,
    Contract\Payment\Refund,
    Contract\Card\Installment
{
    private readonly int $member;
    private readonly string $email;
    private readonly string $password;
    private readonly string $key;
    private readonly string $api;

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
        $this->member = (int) $settings->string('member.id');
        $this->email = $settings->string('email');
        $this->password = $settings->string('password');
        $this->key = $settings->string('store.key');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'ahlpay',
            fields: [
                new Field('memberId', 'MemberId (Üye Kodu)', required: true, path: 'member.id'),
                new Field('email', 'E-posta / UserCode', required: true),
                new Field('password', 'API Parolası', required: true, secret: true),
                new Field('storeKey', 'Hash Parolası (StoreKey)', required: true, secret: true, path: 'store.key'),
            ],
            capabilities: [
                Capability::THREEDS,
                Capability::NONSECURE,
                Capability::CANCEL,
                Capability::REFUND,
                Capability::PARTIAL,
                Capability::QUERY,
                Capability::INSTALLMENTS,
            ],
            currencies: [
                Currency::TRY,
                Currency::USD,
                Currency::EUR,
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
            throw new Config('Ahlpay ödeme için kart bilgisi zorunludur.');
        }

        if ($request->secure && ($request->redirect === null || $request->redirect === '')) {
            throw new Config('Ahlpay 3D ödeme için returnUrl zorunludur.');
        }

        $auth = $this->authenticate($request->order, $request->amount);
        if ($auth instanceof Result) {
            return $auth;
        }

        $total = (string) $request->amount->amount;
        $rnd = 'RND' . $request->order;
        $hash = Signer::hash($this->key, $rnd, $request->order, $total, $auth['merchantId']);

        $payload = [
            'cardNumber' => $request->card->number,
            'expiryDateMonth' => $request->card->mm(),
            'expiryDateYear' => (string) $request->card->year,
            'cvv' => $request->card->cvv,
            'cardHolderName' => $request->card->holder,
            'merchantId' => (int) $auth['merchantId'],
            'totalAmount' => $total,
            'memberId' => $this->member,
            'userCode' => $this->email,
            'txnType' => 'Auth',
            'installmentCount' => (string) ($request->installments > 1 ? $request->installments : 1),
            'currency' => $request->amount->currency->numeric(),
            'orderId' => $request->order,
            'webUrl' => '',
            'description' => $request->description ?? ($request->order . ' nolu sipariş ödemesi'),
            'requestIp' => $request->ip ?? '127.0.0.1',
            'rnd' => $rnd,
            'hash' => $hash,
        ];

        if ($request->secure) {
            $payload['okUrl'] = (string) $request->redirect;
            $payload['failUrl'] = $request->cancel ?? (string) $request->redirect;
            $path = '/api/Payment/Payment3DWithEventRedirect';
        } else {
            $path = '/api/Payment/PaymentNon3D';
        }

        $res = $this->json($path, $payload, $request->order, $request->amount, $auth['header']);
        if ($res instanceof Result) {
            return $res;
        }

        if (($res['isSuccess'] ?? false) === true) {
            if ($request->secure) {
                $html = self::text($res, 'data');
                if ($html !== '') {
                    $pending = new Pending(
                        provider: $this->provider,
                        order: $request->order,
                        amount: $request->amount,
                        capture: $request->capture,
                        reference: $rnd,
                        context: ['merchant' => $auth['merchantId']],
                    );

                    return new Result(
                        status: Status::ACTION,
                        order: $request->order,
                        amount: $request->amount,
                        pending: $pending,
                        action: Action::html($html),
                        raw: $res,
                    );
                }
            } else {
                $data = isset($res['data']) && is_array($res['data']) ? $res['data'] : [];
                /** @var array<string, mixed> $data */

                return new Result(
                    status: Status::PAID,
                    order: $request->order,
                    amount: $request->amount,
                    transaction: self::text($data, 'transactionId') ?: (self::text($data, 'authCode') ?: null),
                    auth: self::text($data, 'authCode') ?: null,
                    raw: $res,
                );
            }
        }

        return new Result(
            status: Status::DECLINED,
            order: $request->order,
            amount: $request->amount,
            error: Codes::map(self::text($res, 'responseCode') ?: null, self::text($res, 'message') ?: null),
            raw: $res,
        );
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        $order = self::text($callback, 'orderId');
        $nonce = self::text($callback, 'rnd');
        if ($order !== $pending->order || ($pending->reference !== null && $nonce !== $pending->reference)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'ORDER_OR_RND_MISMATCH',
                    detail: 'Ahlpay 3D sipariş veya rnd bilgisi uyuşmuyor.',
                ),
            );
        }

        $signature = self::text($callback, 'hash');
        $merchant = $pending->context['merchant'] ?? $pending->context['merchantId'] ?? null;
        $merchant = is_scalar($merchant) ? (string) $merchant : '';
        if ($signature !== '' && $merchant !== '') {
            if (!Signer::verifyHash($signature, $this->key, $nonce, $pending->order, (string) $pending->amount->amount, $merchant)) {
                return new Result(
                    status: Status::FAILED,
                    order: $pending->order,
                    amount: $pending->amount,
                    error: new Error(
                        code: Code::SIGNATURE,
                        remote: 'HASH_MISMATCH',
                        detail: 'Ahlpay 3D hash doğrulaması başarısız.',
                    ),
                );
            }
        }

        $authentication = self::text($callback, 'mdStatus');
        if ($authentication !== '' && !in_array($authentication, ['1', '2', '3', '4'], true)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication,
                    detail: self::text($callback, 'message') ?: 'Ahlpay 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $auth = $this->authenticate($pending->order, $pending->amount);
        if ($auth instanceof Result) {
            return $auth;
        }

        $res = $this->json('/api/Payment/PaymentInquiry', [
            'memberId' => $this->member,
            'merchantId' => (int) $auth['merchantId'],
            'hash' => '',
            'rnd' => $nonce !== '' ? $nonce : ('RND' . $pending->order),
            'orderId' => $pending->order,
        ], $pending->order, $pending->amount, $auth['header']);

        if ($res instanceof Result) {
            return $res;
        }

        $data = isset($res['data']) && is_array($res['data']) ? $res['data'] : [];
        /** @var array<string, mixed> $data */

        $amount = self::text($data, 'totalAmount');
        if ($amount !== '' && $amount !== (string) $pending->amount->amount) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'AMOUNT_MISMATCH',
                    detail: 'Ahlpay sorgu yanıtındaki tutar uyuşmuyor.',
                ),
                raw: $res,
            );
        }

        if (($res['isSuccess'] ?? false) === true) {
            if (isset($this->completed[$pending->order])) {
                return new Result(
                    status: Status::FAILED,
                    order: $pending->order,
                    amount: $pending->amount,
                    error: new Error(
                        code: Code::HONOR,
                        remote: 'DUPLICATE_CALLBACK',
                        detail: 'Bu sipariş zaten onaylandı.',
                    ),
                    raw: $res,
                );
            }

            $this->completed[$pending->order] = true;

            return new Result(
                status: Status::PAID,
                order: $pending->order,
                amount: $pending->amount,
                transaction: self::text($data, 'authCode') ?: null,
                auth: self::text($data, 'authCode') ?: null,
                raw: $res,
            );
        }

        return new Result(
            status: Status::DECLINED,
            order: $pending->order,
            amount: $pending->amount,
            error: Codes::map(self::text($res, 'responseCode') ?: (self::text($data, 'responseCode') ?: null), self::text($res, 'message') ?: null),
            raw: $res,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $auth = $this->authenticate($orderId, $amount);
        if ($auth instanceof Result) {
            return $auth;
        }

        $currency = $amount !== null ? $amount->currency : Currency::TRY;
        $total = $amount !== null ? (string) $amount->amount : '999999900';
        $rnd = 'RND' . $orderId;
        $hash = Signer::hash($this->key, $rnd, $orderId, $total, $auth['merchantId']);

        $res = $this->json('/api/Payment/Void', [
            'memberId' => $this->member,
            'merchantId' => (int) $auth['merchantId'],
            'userCode' => $this->email,
            'txnType' => 'Void',
            'orderId' => $orderId,
            'totalAmount' => $total,
            'currency' => $currency->numeric(),
            'rnd' => $rnd,
            'hash' => $hash,
            'description' => $orderId . ' nolu sipariş iptali',
            'requestIp' => '127.0.0.1',
        ], $orderId, $amount, $auth['header']);

        if ($res instanceof Result) {
            return $res;
        }

        if (($res['isSuccess'] ?? false) === true) {
            return new Result(status: Status::CANCELLED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($res, 'responseCode') ?: null, self::text($res, 'message') ?: null),
            raw: $res,
        );
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $auth = $this->authenticate($orderId, $amount);
        if ($auth instanceof Result) {
            return $auth;
        }

        $total = (string) $amount->amount;
        $rnd = 'RND' . $orderId;
        $hash = Signer::hash($this->key, $rnd, $orderId, $total, $auth['merchantId']);

        $res = $this->json('/api/Payment/Refund', [
            'memberId' => $this->member,
            'merchantId' => (int) $auth['merchantId'],
            'userCode' => $this->email,
            'txnType' => 'Refund',
            'orderId' => $orderId,
            'totalAmount' => $total,
            'currency' => $amount->currency->numeric(),
            'rnd' => $rnd,
            'hash' => $hash,
            'description' => $orderId . ' nolu sipariş iadesi',
            'requestIp' => '127.0.0.1',
        ], $orderId, $amount, $auth['header']);

        if ($res instanceof Result) {
            return $res;
        }

        if (($res['isSuccess'] ?? false) === true) {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($res, 'responseCode') ?: null, self::text($res, 'message') ?: null),
            raw: $res,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $auth = $this->authenticate($orderId, null);
        if ($auth instanceof Result) {
            return $auth;
        }

        $res = $this->json('/api/Payment/PaymentInquiry', [
            'memberId' => $this->member,
            'merchantId' => (int) $auth['merchantId'],
            'hash' => '',
            'rnd' => 'RND' . $orderId,
            'orderId' => $orderId,
        ], $orderId, null, $auth['header']);

        if ($res instanceof Result) {
            return $res;
        }

        if (($res['isSuccess'] ?? false) === true) {
            $data = isset($res['data']) && is_array($res['data']) ? $res['data'] : [];
            /** @var array<string, mixed> $data */

            return new Result(
                status: Status::PAID,
                order: $orderId,
                auth: self::text($data, 'authCode') ?: null,
                raw: $res,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            error: new Error(code: Code::UNMAPPED, detail: self::text($res, 'message') ?: null),
            raw: $res,
        );
    }

    /**
     * List available installment plans for the BIN and amount.
     *
     * @return list<\Vpos\Payment\Installment>
     */
    public function installments(string $bin, Money $amount): array
    {
        $clean = substr(preg_replace('/\D/', '', $bin) ?? '', 0, 8);
        $auth = $this->authenticate('inst-' . $clean, $amount);
        if ($auth instanceof Result) {
            return [];
        }

        $res = $this->json('/api/Payment/CommissionInquiry', [
            'memberId' => $this->member,
            'merchantId' => (int) $auth['merchantId'],
            'txnType' => 'Auth',
            'bin' => $clean,
            'currency' => $amount->currency->numeric(),
            'amount' => (string) $amount->amount,
        ], 'inst-' . $clean, $amount, $auth['header']);

        if ($res instanceof Result || ($res['isSuccess'] ?? false) !== true || !isset($res['data']) || !is_array($res['data'])) {
            return [];
        }

        $options = [];
        foreach ($res['data'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            /** @var array<string, mixed> $item */
            $count = (int) self::text($item, 'installmentNumber');
            $decimal = self::text($item, 'totalAmount');
            if ($count < 1 || $decimal === '') {
                continue;
            }

            $total = Money::of($decimal, $amount->currency);
            $each = new Money((int) intdiv($total->amount + $count - 1, $count), $amount->currency);
            $options[] = new Installment(
                count: $count,
                total: $total,
                each: $each,
                program: self::text($item, 'cardProgram') ?: null,
            );
        }

        return $options;
    }

    /**
     * Obtain credentials for subsequent API calls.
     *
     * @return array{header: string, merchantId: string}|Result
     */
    private function authenticate(string $order, ?Money $amount): array|Result
    {
        $res = $this->json('/api/Security/AuthenticationMerchant', [
            'email' => $this->email,
            'password' => $this->password,
        ], $order, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        $data = isset($res['data']) && is_array($res['data']) ? $res['data'] : [];
        /** @var array<string, mixed> $data */
        $token = self::text($data, 'token');
        $type = self::text($data, 'tokenType') ?: 'Bearer';
        $merchant = self::text($data, 'merchantId');

        if (($res['isSuccess'] ?? false) !== true || $token === '' || $merchant === '') {
            return new Result(
                status: Status::FAILED,
                order: $order,
                amount: $amount,
                error: new Error(
                    code: Code::CONFIG,
                    remote: 'AUTH_FAILED',
                    detail: self::text($res, 'message') ?: 'Ahlpay oturum açma başarısız.',
                ),
                raw: $res,
            );
        }

        return [
            'header' => $type . ' ' . $token,
            'merchantId' => $merchant,
        ];
    }

    /**
     * Send a JSON request and decode the provider response.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|Result
     */
    private function json(
        string $path,
        array $payload,
        string $order,
        ?Money $amount = null,
        ?string $authorization = null,
    ): array|Result {
        $headers = ['Content-Type' => 'application/json; charset=utf-8'];
        if ($authorization !== null) {
            $headers['Authorization'] = $authorization;
        }

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . $path,
                headers: $headers,
                body: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Ahlpay JSON yanıtı ayrıştırılamadı.'),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Ahlpay yanıtı geçersiz.'),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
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
