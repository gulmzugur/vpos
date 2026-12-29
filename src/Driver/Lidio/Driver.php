<?php

declare(strict_types=1);

namespace Vpos\Driver\Lidio;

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
 * Processes payments through Lidio.
 *
 * @phpstan-import-type Settings from Provider
 */
final class Driver implements
    Contract\Driver,
    Contract\Payment\Complete,
    Contract\Payment\Query,
    Contract\Payment\Cancel,
    Contract\Payment\Refund,
    Contract\Payment\Recur
{
    private readonly string $merchant;
    private readonly string $key;
    private readonly string $secret;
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
        $this->merchant = $settings->string('merchant.code');
        $this->key = $settings->string('api.key');
        $this->secret = $settings->string('merchant.key');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'lidio',
            fields: [
                new Field('merchantCode', 'MerchantCode (Üye İşyeri Kodu)', required: true, path: 'merchant.code'),
                new Field('apiKey', 'API Key (MxS2S yetkilendirme anahtarı)', required: true, secret: true, path: 'api.key'),
                new Field('merchantKey', 'MerchantKey (3D ReturnURL hash anahtarı)', required: true, secret: true, path: 'merchant.key'),
            ],
            capabilities: [
                Capability::THREEDS,
                Capability::NONSECURE,
                Capability::PREAUTH,
                Capability::CANCEL,
                Capability::REFUND,
                Capability::PARTIAL,
                Capability::QUERY,
                Capability::RECUR,
            ],
            currencies: [
                Currency::TRY,
                Currency::USD,
                Currency::EUR,
                Currency::GBP,
                Currency::CHF,
                Currency::RUB,
                Currency::AED,
                Currency::JPY,
                Currency::KWD,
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
            throw new Config('Lidio kart ödemesi için kart bilgisi zorunludur.');
        }

        if ($request->secure && ($request->redirect === null || $request->redirect === '')) {
            throw new Config('Lidio 3D ödeme için returnUrl zorunludur.');
        }

        $email = $request->email ?? 'musteri@example.com';
        $decimal = $request->amount->format();

        $payload = [
            'orderId' => $request->order,
            'totalAmount' => $decimal,
            'currency' => $request->amount->currency->value,
            'customerInfo' => [
                'email' => $email,
                'name' => $request->name ?? $request->card->holder,
                'phone' => $request->phone ?? '',
            ],
            'paymentInstrument' => 'NewCard',
            'paymentInstrumentInfo' => [
                'newCard' => [
                    'processType' => $request->capture ? 'sales' : 'preauth',
                    'cardInfo' => [
                        'cardHolderName' => $request->card->holder,
                        'cardNumber' => $request->card->number,
                        'lastMonth' => $request->card->month,
                        'lastYear' => $request->card->year,
                    ],
                    'use3DSecure' => $request->secure,
                    'cvv' => $request->card->cvv,
                    'installmentCount' => $request->installments > 1 ? $request->installments : 0,
                    'loyaltyPointUsage' => 'None',
                ],
            ],
            'clientIp' => $request->ip ?? '127.0.0.1',
            'clientType' => 'Web',
        ];

        if ($request->secure) {
            $payload['returnUrl'] = (string) $request->redirect;
        }

        $res = $this->json('/ProcessPayment', $payload, $request->order, $request->amount);
        if ($res instanceof Result) {
            return $res;
        }

        $result = self::text($res, 'result');
        $info = isset($res['paymentInfo']) && is_array($res['paymentInfo']) ? $res['paymentInfo'] : [];
        /** @var array<string, mixed> $info */

        if ($request->secure && $result === 'RedirectFormCreated') {
            $form = self::text($res, 'redirectForm');
            if ($form !== '') {
                $pending = new Pending(
                    provider: $this->provider,
                    order: $request->order,
                    amount: $request->amount,
                    capture: $request->capture,
                    reference: self::text($info, 'systemTransId') ?: null,
                    context: ['customer' => $email],
                );

                return new Result(
                    status: Status::ACTION,
                    order: $request->order,
                    amount: $request->amount,
                    pending: $pending,
                    action: Action::html($form),
                    raw: $res,
                );
            }
        }

        if (!$request->secure && $result === 'Success') {
            return new Result(
                status: $request->capture ? Status::PAID : Status::AUTHORIZED,
                order: $request->order,
                amount: $request->amount,
                transaction: self::text($info, 'systemTransId') ?: null,
                raw: $res,
            );
        }

        $code = self::text($res, 'resultDetail') ?: $result;

        return new Result(
            status: Status::DECLINED,
            order: $request->order,
            amount: $request->amount,
            error: Codes::map($code !== '' ? $code : null, self::text($res, 'resultMessage') ?: null),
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
        $customer = is_string($pending->context['customer'] ?? null) ? $pending->context['customer'] : '';
        if (!Signer::verifyReturnHash($callback, $this->secret, $customer)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'HASH_MISMATCH',
                    detail: 'Lidio 3D ReturnURL Hash doğrulaması başarısız.',
                ),
            );
        }

        $order = self::text($callback, 'OrderId');
        $received = self::text($callback, 'TotalAmount');
        $transaction = self::text($callback, 'SystemTransId');

        if (
            $order !== $pending->order
            || ($received === '' || Money::of($received, $pending->amount->currency)->amount !== $pending->amount->amount)
            || ($pending->reference !== null && $pending->reference !== '' && $transaction !== '' && $transaction !== $pending->reference)
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'Lidio 3D sipariş, tutar veya işlem numarası uyuşmuyor.',
                ),
            );
        }

        $outcome = self::text($callback, 'Result');
        $authentication = self::text($callback, 'MDStatus');
        if (
            $outcome !== '3DSuccess'
            || ($authentication !== '' && !in_array($authentication, ['1', '2', '3', '4'], true))
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $outcome !== '' ? $outcome : '3DFailed',
                    detail: 'Lidio 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $res = $this->json('/FinishPaymentProcess', [
            'orderId' => $pending->order,
            'totalAmount' => $pending->amount->format(),
            'currency' => $pending->amount->currency->value,
            'systemTransId' => $transaction !== '' ? $transaction : ($pending->reference ?? ''),
            'paymentInstrument' => 'NewCard',
            'paymentInstrumentInfo' => ['newCard' => new \stdClass()],
        ], $pending->order, $pending->amount);

        if ($res instanceof Result) {
            return $res;
        }

        $result = self::text($res, 'result');
        $info = isset($res['paymentInfo']) && is_array($res['paymentInfo']) ? $res['paymentInfo'] : [];
        /** @var array<string, mixed> $info */

        $processed = self::text($info, 'amountProcessed');
        if ($processed !== '' && Money::of($processed, $pending->amount->currency)->amount !== $pending->amount->amount) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'AMOUNT_MISMATCH',
                    detail: 'Lidio tamamlama yanıtındaki tutar uyuşmuyor.',
                ),
                raw: $res,
            );
        }

        if ($result === 'Success') {
            return new Result(
                status: $pending->capture ? Status::PAID : Status::AUTHORIZED,
                order: $pending->order,
                amount: $pending->amount,
                transaction: self::text($info, 'systemTransId') ?: ($transaction !== '' ? $transaction : null),
                raw: $res,
            );
        }

        $code = self::text($res, 'resultDetail') ?: $result;

        return new Result(
            status: Status::DECLINED,
            order: $pending->order,
            amount: $pending->amount,
            error: Codes::map($code !== '' ? $code : null, self::text($res, 'resultMessage') ?: null),
            raw: $res,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $res = $this->json('/Cancel', [
            'orderId' => $orderId,
            'paymentInstrument' => 'NewCard',
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        if (self::text($res, 'result') === 'Success') {
            return new Result(status: Status::CANCELLED, order: $orderId, amount: $amount, raw: $res);
        }

        $code = self::text($res, 'resultDetail') ?: self::text($res, 'result');

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map($code !== '' ? $code : null, self::text($res, 'resultMessage') ?: null),
            raw: $res,
        );
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $res = $this->json('/Refund', [
            'orderId' => $orderId,
            'totalAmount' => $amount->format(),
            'currency' => $amount->currency->value,
            'paymentInstrument' => 'NewCard',
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        if (self::text($res, 'result') === 'Success') {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, raw: $res);
        }

        $code = self::text($res, 'resultDetail') ?: self::text($res, 'result');

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map($code !== '' ? $code : null, self::text($res, 'resultMessage') ?: null),
            raw: $res,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $res = $this->json('/PaymentInquiry', [
            'orderId' => $orderId,
            'paymentInstrument' => 'NewCard',
        ], $orderId);

        if ($res instanceof Result) {
            return $res;
        }

        $info = isset($res['paymentInfo']) && is_array($res['paymentInfo']) ? $res['paymentInfo'] : [];
        /** @var array<string, mixed> $info */

        if (self::text($res, 'result') === 'Success') {
            if (($info['isCancelled'] ?? false) === true) {
                return new Result(status: Status::CANCELLED, order: $orderId, raw: $res);
            }

            if (($info['isFullRefunded'] ?? false) === true || ($info['isRefunded'] ?? false) === true) {
                return new Result(status: Status::REFUNDED, order: $orderId, raw: $res);
            }

            return new Result(
                status: Status::PAID,
                order: $orderId,
                transaction: self::text($info, 'systemTransId') ?: null,
                raw: $res,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            error: new Error(
                code: Code::UNMAPPED,
                remote: self::text($res, 'resultDetail') ?: null,
                detail: self::text($res, 'resultMessage') ?: null,
            ),
            raw: $res,
        );
    }

    /**
     * Charge a stored payment method.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function recur(Request $request): Result
    {
        if ($request->token === null || $request->token === '') {
            throw new Config('Lidio tekrarlı ödeme için cardToken zorunludur.');
        }

        $res = $this->json('/ProcessPayment', [
            'orderId' => $request->order,
            'totalAmount' => $request->amount->format(),
            'currency' => $request->amount->currency->value,
            'isRecurring' => true,
            'customerInfo' => [
                'email' => $request->email ?? 'musteri@example.com',
                'name' => $request->name ?? 'Musteri',
            ],
            'paymentInstrument' => 'Stored',
            'paymentInstrumentInfo' => [
                'storedCard' => [
                    'processType' => $request->capture ? 'sales' : 'preauth',
                    'cardToken' => $request->token,
                    'use3DSecure' => false,
                    'installmentCount' => $request->installments > 1 ? $request->installments : 0,
                    'loyaltyPointUsage' => 'None',
                    'verificationInfo' => [
                        'hostedVerification' => false,
                        'verificationMethods' => [],
                    ],
                ],
            ],
            'clientIp' => $request->ip ?? '127.0.0.1',
            'clientType' => 'Web',
        ], $request->order, $request->amount);

        if ($res instanceof Result) {
            return $res;
        }

        $info = isset($res['paymentInfo']) && is_array($res['paymentInfo']) ? $res['paymentInfo'] : [];
        /** @var array<string, mixed> $info */

        if (self::text($res, 'result') === 'Success') {
            return new Result(
                status: $request->capture ? Status::PAID : Status::AUTHORIZED,
                order: $request->order,
                amount: $request->amount,
                transaction: self::text($info, 'systemTransId') ?: null,
                raw: $res,
            );
        }

        $code = self::text($res, 'resultDetail') ?: self::text($res, 'result');

        return new Result(
            status: Status::DECLINED,
            order: $request->order,
            amount: $request->amount,
            error: Codes::map($code !== '' ? $code : null, self::text($res, 'resultMessage') ?: null),
            raw: $res,
        );
    }

    /**
     * Send a JSON request and decode the provider response.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|Result
     */
    private function json(string $path, array $payload, string $order, ?Money $amount = null): array|Result
    {
        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . $path,
                headers: [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Authorization' => 'MxS2S ' . $this->key,
                    'MerchantCode' => $this->merchant,
                ],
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Lidio JSON yanıtı ayrıştırılamadı.'),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Lidio yanıtı geçersiz.'),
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
