<?php

declare(strict_types=1);

namespace Vpos\Driver\Tosla;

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
 * Processes payments through Tosla.
 *
 * @phpstan-import-type Settings from Provider
 */
final class Driver implements
    Contract\Driver,
    Contract\Payment\Complete,
    Contract\Payment\Query,
    Contract\Payment\Cancel,
    Contract\Payment\Refund,
    Contract\Payment\Capture
{
    private readonly string $client;
    private readonly string $username;
    private readonly string $password;
    private readonly string $api;
    private readonly string $secure;
    private readonly string $hosted;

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
        $this->client = $settings->string('client.id');
        $this->username = $settings->string('api.user');
        $this->password = $settings->string('api.password');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
        $this->secure = $endpoints->require('3d');
        $this->hosted = rtrim($endpoints->require('hosted'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'tosla',
            fields: [
                new Field('clientId', 'ClientId (Üye İşyeri No)', required: true, path: 'client.id'),
                new Field('apiUser', 'ApiUser (API Kullanıcı Adı)', required: true, path: 'api.user'),
                new Field('apiPass', 'ApiPass (API Parolası)', required: true, secret: true, path: 'api.password'),
            ],
            capabilities: [
                Capability::THREEDS,
                Capability::HOSTED,
                Capability::NONSECURE,
                Capability::PREAUTH,
                Capability::CAPTURE,
                Capability::CANCEL,
                Capability::REFUND,
                Capability::PARTIAL,
                Capability::QUERY,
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
        if (!$request->hosted && $request->card === null) {
            throw new Config('Tosla ödeme için kart bilgisi zorunludur.');
        }

        if (!$request->secure) {
            return $this->direct($request);
        }

        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('Tosla 3D ödeme için returnUrl zorunludur.');
        }

        $path = $request->capture ? 'threeDPayment' : 'threeDPreAuth';
        $payload = $this->sign([
            'callbackUrl' => $request->redirect,
            'orderId' => $request->order,
            'amount' => $request->amount->amount,
            'currency' => (int) $request->amount->currency->numeric(),
            'installmentCount' => $request->installments > 1 ? $request->installments : 0,
        ]);

        $res = $this->json($this->api . '/' . $path, $payload, $request->order, $request->amount);
        if ($res instanceof Result) {
            return $res;
        }

        $code = self::text($res, 'Code');
        $session = self::text($res, 'ThreeDSessionId');
        if ($code !== '0' || $session === '') {
            return new Result(
                status: Status::DECLINED,
                order: $request->order,
                amount: $request->amount,
                error: Codes::map($code !== '' ? $code : null, self::text($res, 'Message') ?: null),
                raw: $res,
            );
        }

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            reference: $session,
        );

        if ($request->hosted) {
            return new Result(
                status: Status::ACTION,
                order: $request->order,
                amount: $request->amount,
                pending: $pending,
                action: Action::redirect($this->hosted . '/' . $session),
                raw: $res,
            );
        }

        $card = $request->card;

        return new Result(
            status: Status::ACTION,
            order: $request->order,
            amount: $request->amount,
            pending: $pending,
            action: Action::post($this->secure, [
                'ThreeDSessionId' => $session,
                'CardHolderName' => $card->holder,
                'CardNo' => $card->number,
                'ExpireDate' => $card->mm() . '/' . $card->yy(),
                'Cvv' => $card->cvv,
            ]),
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
        if (!Signer::verify3DCallback($callback, $this->password, $this->client, $this->username)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'HASH_MISMATCH',
                    detail: 'Tosla 3D Hash doğrulaması başarısız.',
                ),
            );
        }

        $order = self::text($callback, 'OrderId');
        $received = self::text($callback, 'Amount');
        if (
            $order !== $pending->order
            || ($received !== '' && $received !== (string) $pending->amount->amount)
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'Tosla 3D sipariş veya tutar bilgisi uyuşmuyor.',
                ),
            );
        }

        $authentication = self::text($callback, 'MdStatus');
        if (!in_array($authentication, ['1', '2', '3', '4'], true)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication !== '' ? $authentication : 'MD_STATUS_FAIL',
                    detail: self::text($callback, 'MdErrorMessage') ?: 'Tosla 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $bank = self::text($callback, 'BankResponseCode');
        $code = self::text($callback, 'Code');
        if ($bank === '00' || ($bank === '' && $code === '0')) {
            if (isset($this->completed[$pending->order])) {
                return new Result(
                    status: Status::FAILED,
                    order: $pending->order,
                    amount: $pending->amount,
                    error: new Error(
                        code: Code::HONOR,
                        remote: 'DUPLICATE_CALLBACK',
                        detail: 'Bu sipariş için 3D dönüşü zaten işlendi.',
                    ),
                    raw: $callback,
                );
            }

            $this->completed[$pending->order] = true;

            return new Result(
                status: $pending->capture ? Status::PAID : Status::AUTHORIZED,
                order: $pending->order,
                amount: $pending->amount,
                transaction: self::text($callback, 'HostReferenceNumber') ?: (self::text($callback, 'TransactionId') ?: null),
                auth: self::text($callback, 'AuthCode') ?: null,
                raw: $callback,
            );
        }

        $reason = $bank !== '' ? $bank : ($code !== '' ? $code : null);

        return new Result(
            status: Status::DECLINED,
            order: $pending->order,
            amount: $pending->amount,
            error: Codes::map($reason, self::text($callback, 'BankResponseMessage') ?: (self::text($callback, 'Message') ?: null)),
            raw: $callback,
        );
    }

    /**
     * Collect all or part of an authorized amount.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($amount === null) {
            throw new Config('Tosla ön provizyon kapama için tutar zorunludur.');
        }

        $res = $this->json($this->api . '/postAuth', $this->sign([
            'orderId' => $orderId,
            'amount' => $amount->amount,
        ]), $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        if (self::text($res, 'Code') === '0') {
            return new Result(status: Status::PAID, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($res, 'BankResponseCode') ?: self::text($res, 'Code'), self::text($res, 'Message') ?: null),
            raw: $res,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $res = $this->json($this->api . '/void', $this->sign([
            'orderId' => $orderId,
        ]), $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        if (self::text($res, 'Code') === '0') {
            return new Result(status: Status::CANCELLED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($res, 'BankResponseCode') ?: self::text($res, 'Code'), self::text($res, 'Message') ?: null),
            raw: $res,
        );
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $res = $this->json($this->api . '/refund', $this->sign([
            'orderId' => $orderId,
            'amount' => $amount->amount,
        ]), $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        if (self::text($res, 'Code') === '0') {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($res, 'BankResponseCode') ?: self::text($res, 'Code'), self::text($res, 'Message') ?: null),
            raw: $res,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $res = $this->json($this->api . '/inquiry', $this->sign([
            'orderId' => $orderId,
        ]), $orderId);

        if ($res instanceof Result) {
            return $res;
        }

        if (self::text($res, 'Code') === '0' && self::text($res, 'BankResponseCode') === '00') {
            return new Result(
                status: Status::PAID,
                order: $orderId,
                transaction: self::text($res, 'HostReferenceNumber') ?: null,
                auth: self::text($res, 'AuthCode') ?: null,
                raw: $res,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            error: new Error(code: Code::UNMAPPED, remote: self::text($res, 'Code') ?: null, detail: self::text($res, 'Message') ?: null),
            raw: $res,
        );
    }

    /**
     * Submit a payment without a 3D Secure challenge.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    private function direct(Request $request): Result
    {
        $card = $request->card;
        if ($card === null) {
            throw new Config('Tosla Non-3D ödeme için kart bilgisi zorunludur.');
        }

        $res = $this->json($this->api . '/Payment', $this->sign([
            'orderId' => $request->order,
            'amount' => $request->amount->amount,
            'currency' => (int) $request->amount->currency->numeric(),
            'installmentCount' => $request->installments > 1 ? $request->installments : 0,
            'cardHolderName' => $card->holder,
            'cardNo' => $card->number,
            'expireDate' => $card->mm() . $card->yy(),
            'cvv' => $card->cvv,
        ]), $request->order, $request->amount);

        if ($res instanceof Result) {
            return $res;
        }

        if (self::text($res, 'Code') === '0' && self::text($res, 'BankResponseCode') === '00') {
            return new Result(
                status: Status::PAID,
                order: $request->order,
                amount: $request->amount,
                transaction: self::text($res, 'HostReferenceNumber') ?: null,
                auth: self::text($res, 'AuthCode') ?: null,
                raw: $res,
            );
        }

        $code = self::text($res, 'BankResponseCode') ?: self::text($res, 'Code');

        return new Result(
            status: Status::DECLINED,
            order: $request->order,
            amount: $request->amount,
            error: Codes::map($code !== '' ? $code : null, self::text($res, 'Message') ?: null),
            raw: $res,
        );
    }

    /**
     * Add authentication fields to the request.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function sign(array $fields): array
    {
        $rnd = bin2hex(random_bytes(8));
        $interval = gmdate('YmdHis');

        return array_merge([
            'clientId' => $this->client,
            'apiUser' => $this->username,
            'rnd' => $rnd,
            'timeSpan' => $interval,
            'hash' => Signer::requestHash($this->password, $this->client, $this->username, $rnd, $interval),
        ], $fields);
    }

    /**
     * Send a JSON request and decode the provider response.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|Result
     */
    private function json(string $url, array $payload, string $order, ?Money $amount = null): array|Result
    {
        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $url,
                headers: ['Content-Type' => 'application/json; charset=utf-8'],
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tosla JSON yanıtı ayrıştırılamadı.'),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tosla yanıtı geçersiz.'),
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
