<?php

declare(strict_types=1);

namespace Vpos\Driver\Tami;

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
 * Processes payments through Tami.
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
    private readonly string $merchant;
    private readonly string $terminal;
    private readonly string $secret;
    private readonly string $kid;
    private readonly string $key;
    private readonly string $api;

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
        $this->merchant = $settings->string('merchant.number');
        $this->terminal = $settings->string('terminal.number');
        $this->secret = $settings->string('secret.key');
        $this->kid = $settings->string('signing.id');
        $this->key = $settings->string('signing.key');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'tami',
            fields: [
                new Field('merchantNumber', 'Üye İşyeri No (merchantNumber)', required: true, path: 'merchant.number'),
                new Field('terminalNumber', 'Terminal No (terminalNumber)', required: true, path: 'terminal.number'),
                new Field('secretKey', 'API Gizli Anahtarı (secretKey)', required: true, secret: true, path: 'secret.key'),
                new Field('fixedKidValue', 'JWK Anahtar Kimliği (fixedKidValue)', required: true, path: 'signing.id'),
                new Field('fixedKValue', 'JWK Gizli Anahtarı (fixedKValue)', required: true, secret: true, path: 'signing.key'),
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
            throw new Config('Tami ödeme için kart bilgisi zorunludur.');
        }

        if ($request->secure && ($request->redirect === null || $request->redirect === '')) {
            throw new Config('Tami 3D ödeme için returnUrl zorunludur.');
        }

        $body = [
            'amount' => $request->amount->format(),
            'orderId' => $request->order,
            'currency' => $request->amount->currency->value,
            'installmentCount' => $request->installments > 1 ? $request->installments : 1,
            'paymentGroup' => 'OTHER',
            'card' => [
                'holderName' => $request->card->holder,
                'cvv' => $request->card->cvv,
                'number' => $request->card->number,
                'expireMonth' => $request->card->month,
                'expireYear' => $request->card->year,
            ],
            'buyer' => [
                'ipAddress' => $request->ip ?? '127.0.0.1',
                'name' => $request->name ?? 'Musteri',
                'emailAddress' => $request->email ?? 'musteri@example.com',
                'phoneNumber' => $request->phone ?? '05000000000',
            ],
        ];

        if ($request->secure) {
            $body['callbackUrl'] = (string) $request->redirect;
        }

        $res = $this->submit('/payment/auth', $body, $request->order, $request->amount);
        if ($res instanceof Result) {
            return $res;
        }

        if (($res['success'] ?? false) === true) {
            if ($request->secure) {
                $encoded = self::text($res, 'threeDSHtmlContent');
                $html = $encoded !== '' ? base64_decode($encoded, true) : false;
                if (is_string($html) && $html !== '') {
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
                        action: Action::html($html),
                        raw: $res,
                    );
                }
            } else {
                return new Result(
                    status: Status::PAID,
                    order: $request->order,
                    amount: $request->amount,
                    transaction: self::text($res, 'bankReferenceNumber') ?: null,
                    auth: self::text($res, 'authCode') ?: null,
                    raw: $res,
                );
            }
        }

        return new Result(
            status: Status::DECLINED,
            order: $request->order,
            amount: $request->amount,
            error: Codes::map(self::text($res, 'errorCode') ?: null, self::text($res, 'errorMessage') ?: null),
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
        if ($order !== $pending->order) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'ORDER_MISMATCH',
                    detail: 'Tami 3D sipariş numarası uyuşmuyor.',
                ),
            );
        }

        $signature = self::text($callback, 'securityHash');
        if ($signature !== '' && !Signer::verifyJwkToken($signature, $this->key)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'HASH_MISMATCH',
                    detail: 'Tami 3D securityHash doğrulaması başarısız.',
                ),
            );
        }

        $success = strtolower(self::text($callback, 'success'));
        if ($success !== 'true' && $success !== '1') {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: self::text($callback, 'errorCode') ?: '3D_FAIL',
                    detail: self::text($callback, 'errorMessage') ?: 'Tami 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $res = $this->submit('/payment/complete-3ds', [
            'orderId' => $pending->order,
        ], $pending->order, $pending->amount);

        if ($res instanceof Result) {
            return $res;
        }

        $remote = self::text($res, 'orderId');
        $amount = self::text($res, 'amount');
        if (
            ($remote !== '' && $remote !== $pending->order)
            || ($amount !== '' && $amount !== $pending->amount->format())
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'Tami tamamlama yanıtındaki sipariş veya tutar uyuşmuyor.',
                ),
                raw: $res,
            );
        }

        if (($res['success'] ?? false) === true) {
            return new Result(
                status: Status::PAID,
                order: $pending->order,
                amount: $pending->amount,
                transaction: self::text($res, 'bankReferenceNumber') ?: null,
                auth: self::text($res, 'authCode') ?: null,
                raw: $res,
            );
        }

        return new Result(
            status: Status::DECLINED,
            order: $pending->order,
            amount: $pending->amount,
            error: Codes::map(self::text($res, 'errorCode') ?: null, self::text($res, 'errorMessage') ?: null),
            raw: $res,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $res = $this->submit('/payment/reverse', [
            'orderId' => $orderId,
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        if (($res['success'] ?? false) === true) {
            return new Result(status: Status::CANCELLED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($res, 'errorCode') ?: null, self::text($res, 'errorMessage') ?: null),
            raw: $res,
        );
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $res = $this->submit('/payment/reverse', [
            'orderId' => $orderId,
            'amount' => $amount->format(),
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        if (($res['success'] ?? false) === true) {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($res, 'errorCode') ?: null, self::text($res, 'errorMessage') ?: null),
            raw: $res,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $signed = Signer::createSignedRequest(
            body: [
                'orderId' => $orderId,
                'isTransactionDetail' => true,
            ],
            merchantNumber: $this->merchant,
            terminalNumber: $this->terminal,
            kidValue: $this->kid,
            kValue: $this->key,
        );

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . '/api/v0/payment/orderQuery',
                headers: [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Accept-Language' => 'tr',
                    'PG-Api-Version' => 'v4',
                    'PG-Auth-Token' => Signer::authToken($this->merchant, $this->terminal, $this->secret),
                    'CorrelationId' => 'Correlation' . bin2hex(random_bytes(16)),
                ],
                body: json_encode(['signedRequest' => $signed], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ));
        } catch (Network $e) {
            if ($e->timeout || $e->sent) {
                return new Result(
                    status: Status::UNKNOWN,
                    order: $orderId,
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
                order: $orderId,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tami sorgu JSON yanıtı ayrıştırılamadı.'),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $orderId,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tami sorgu yanıtı geçersiz.'),
            );
        }

        /** @var array<string, mixed> $decoded */
        if (isset($decoded['signedResponse']) && is_string($decoded['signedResponse']) && $decoded['signedResponse'] !== '') {
            $body = Signer::verifySignedResponse(
                signedResponse: $decoded['signedResponse'],
                merchantNumber: $this->merchant,
                terminalNumber: $this->terminal,
                kValue: $this->key,
            );

            if ($body === null) {
                return new Result(
                    status: Status::FAILED,
                    order: $orderId,
                    error: new Error(
                        code: Code::SIGNATURE,
                        detail: 'Tami signedResponse imzası veya aud alanı doğrulanamadı.',
                    ),
                );
            }
        } else {
            $body = $decoded;
        }

        $success = $body['success'] ?? null;
        $approved = $success === true || $success === 'true';

        if (!$approved) {
            $code = self::text($body, 'errorCode');
            $message = self::text($body, 'errorMessage');
            if ($code !== '') {
                $error = Codes::map($code, $message !== '' ? $message : null);

                return new Result(
                    status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                    order: $orderId,
                    error: $error,
                    raw: $body,
                );
            }

            return new Result(
                status: Status::UNKNOWN,
                order: $orderId,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan Tami sorgu yanıtı.'),
                raw: $body,
            );
        }

        $content = isset($body['content']) && is_array($body['content']) ? $body['content'] : [];
        /** @var array<string, mixed>|null $order */
        $order = null;
        foreach ($content as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $order = $item;
                break;
            }
        }

        if ($order === null) {
            return new Result(
                status: Status::PENDING,
                order: $orderId,
                raw: $body,
            );
        }

        $outcome = strtoupper(self::text($order, 'paymentStatus'));
        $state = strtoupper(self::text($order, 'orderStatus'));

        $authorization = null;
        $reference = null;
        if (isset($order['transactions']) && is_array($order['transactions'])) {
            foreach ($order['transactions'] as $tx) {
                if (!is_array($tx)) {
                    continue;
                }
                /** @var array<string, mixed> $tx */
                $ac = self::text($tx, 'bankAuthCode');
                $rn = self::text($tx, 'bankReferenceNumber');
                if ($ac !== '') {
                    $authorization = $ac;
                }
                if ($rn !== '') {
                    $reference = $rn;
                }
            }
        }

        if ($outcome === 'SUCCESS') {
            $status = match ($state) {
                'REVERSE' => Status::CANCELLED,
                'REFUND' => Status::REFUNDED,
                'PARTIAL_REFUND' => Status::PARTIAL,
                'PRE_AUTH' => Status::AUTHORIZED,
                default => Status::PAID,
            };

            return new Result(
                status: $status,
                order: $orderId,
                transaction: $reference,
                auth: $authorization,
                reference: $reference,
                raw: $body,
            );
        }

        if ($outcome === 'NOT_COMPLETED' || $outcome === '') {
            return new Result(
                status: Status::PENDING,
                order: $orderId,
                transaction: $reference,
                reference: $reference,
                raw: $body,
            );
        }

        if ($outcome === 'TIME_OUT') {
            return new Result(
                status: Status::UNKNOWN,
                order: $orderId,
                transaction: $reference,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tami işlem zaman aşımına uğradı.'),
                raw: $body,
            );
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            transaction: $reference,
            error: Codes::map(self::text($body, 'errorCode') ?: 'FAIL', self::text($body, 'errorMessage') ?: null),
            raw: $body,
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
        $res = $this->submit('/installment/installment-info', [
            'binNumber' => $clean,
        ], 'inst-' . $clean, $amount);

        if ($res instanceof Result || ($res['success'] ?? false) !== true || ($res['isInstallment'] ?? false) !== true) {
            return [];
        }

        $list = isset($res['installments']) && is_array($res['installments']) ? $res['installments'] : [];
        $options = [];

        foreach ($list as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $count = (int) $item;
            if ($count < 1) {
                continue;
            }

            $each = new Money(intdiv($amount->amount + $count - 1, $count), $amount->currency);
            $options[] = new Installment(
                count: $count,
                total: $amount,
                each: $each,
                program: self::text($res, 'cardBrand') ?: null,
            );
        }

        return $options;
    }

    /**
     * Send an authenticated request and validate the response.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>|Result
     */
    private function submit(string $path, array $body, string $order, ?Money $amount = null): array|Result
    {
        $body['securityHash'] = Signer::jwkSignature($body, $this->kid, $this->key);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . $path,
                headers: [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Accept-Language' => 'tr',
                    'PG-Api-Version' => 'v3',
                    'PG-Auth-Token' => Signer::authToken($this->merchant, $this->terminal, $this->secret),
                    'correlationId' => 'Correlation' . bin2hex(random_bytes(16)),
                ],
                body: json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tami JSON yanıtı ayrıştırılamadı.'),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tami yanıtı geçersiz.'),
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
