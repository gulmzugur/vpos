<?php

declare(strict_types=1);

namespace Vpos\Driver\Craftgate;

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
use Vpos\Enum\Scheme;
use Vpos\Enum\Status;
use Vpos\Failure\Config;
use Vpos\Failure\Failure;
use Vpos\Failure\Transport as Network;
use Vpos\Http;
use Vpos\Payment\Action;
use Vpos\Payment\Bin;
use Vpos\Payment\Card;
use Vpos\Payment\Error;
use Vpos\Payment\Installment;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;
use Vpos\Payment\Stored;

/**
 * Processes payments through Craftgate.
 *
 * @phpstan-import-type Settings from Provider
 */
final class Driver implements
    Contract\Driver,
    Contract\Payment\Complete,
    Contract\Payment\Query,
    Contract\Payment\Cancel,
    Contract\Payment\Refund,
    Contract\Payment\Capture,
    Contract\Payment\Recur,
    Contract\Payment\Link,
    Contract\Payment\Webhook,
    Contract\Card\Bin,
    Contract\Card\Installment,
    Contract\Card\Store
{
    private readonly string $key;
    private readonly string $secret;
    private readonly string $webhook;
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
        $this->key = $settings->string('api.key');
        $this->secret = $settings->string('secret.key');
        $webhook = $settings->value('webhook.key');
        $this->webhook = is_string($webhook)
            ? $webhook
            : '';

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->base = rtrim($endpoints->require('api'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'craftgate',
            fields: [
                new Field('apiKey', 'API Key (x-api-key)', required: true, path: 'api.key'),
                new Field('secretKey', 'Secret Key', required: true, secret: true, path: 'secret.key'),
                new Field('webhookKey', 'Webhook Gizli Anahtarı (merchantHookKey)', required: false, secret: true, path: 'webhook.key'),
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
                Capability::BIN,
                Capability::INSTALLMENTS,
                Capability::STORE,
                Capability::RECUR,
                Capability::LINK,
                Capability::WEBHOOK,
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
        if ($request->hosted) {
            return $this->checkout($request);
        }

        if ($request->card === null) {
            throw new Config('Craftgate kart ödemesi için kart bilgisi zorunludur.');
        }

        if ($request->secure && ($request->redirect === null || $request->redirect === '')) {
            throw new Config('Craftgate 3D ödeme için returnUrl zorunludur.');
        }

        $price = $request->amount->format();
        $payload = [
            'price' => $price,
            'paidPrice' => $price,
            'walletPrice' => '0.00',
            'installment' => $request->installments > 1 ? $request->installments : 1,
            'currency' => $request->amount->currency->value,
            'paymentGroup' => 'PRODUCT',
            'paymentPhase' => $request->capture ? 'AUTH' : 'PRE_AUTH',
            'conversationId' => $request->order,
            'card' => [
                'cardHolderName' => $request->card->holder,
                'cardNumber' => $request->card->number,
                'expireYear' => (string) $request->card->year,
                'expireMonth' => $request->card->mm(),
                'cvc' => $request->card->cvv,
            ],
            'items' => [
                [
                    'externalId' => $request->order,
                    'name' => $request->description ?? ('Sipariş ' . $request->order),
                    'price' => $price,
                ],
            ],
        ];

        if ($request->secure) {
            $payload['callbackUrl'] = (string) $request->redirect;
            $res = $this->request('POST', '/payment/v1/card-payments/3ds-init', $payload, $request->order, $request->amount);
            if ($res instanceof Result) {
                return $res;
            }

            $data = $this->extract($res);
            $encoded = self::text($data, 'htmlContent');
            $html = $encoded !== '' ? base64_decode($encoded, true) : false;
            $payment = self::text($data, 'paymentId');

            if (is_string($html) && $html !== '') {
                $pending = new Pending(
                    provider: $this->provider,
                    order: $request->order,
                    amount: $request->amount,
                    capture: $request->capture,
                    reference: $payment !== '' ? $payment : null,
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

            return $this->decline($res, $request->order, $request->amount);
        }

        $res = $this->request('POST', '/payment/v1/card-payments', $payload, $request->order, $request->amount);
        if ($res instanceof Result) {
            return $res;
        }

        $data = $this->extract($res);
        if (strtoupper(self::text($data, 'paymentStatus')) === 'SUCCESS') {
            return new Result(
                status: $request->capture ? Status::PAID : Status::AUTHORIZED,
                order: $request->order,
                amount: $request->amount,
                transaction: self::text($data, 'id') ?: null,
                auth: self::text($data, 'authCode') ?: null,
                raw: $res,
            );
        }

        return $this->decline($res, $request->order, $request->amount);
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        if (($pending->context['hosted'] ?? false) === true) {
            return $this->finish($pending, $callback);
        }

        $payment = self::text($callback, 'paymentId');
        $conversation = self::text($callback, 'conversationId');
        if (
            ($pending->reference !== null && $pending->reference !== '' && $payment !== $pending->reference)
            || ($conversation !== '' && $conversation !== $pending->order)
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'Craftgate 3D paymentId veya conversationId uyuşmuyor.',
                ),
            );
        }

        $status = strtoupper(self::text($callback, 'status'));
        $authentication = self::text($callback, 'mdStatus');
        if (
            ($status !== '' && $status !== 'SUCCESS')
            || ($authentication !== '' && !in_array($authentication, ['1', '2', '3', '4'], true))
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication !== '' ? $authentication : '3D_FAIL',
                    detail: 'Craftgate 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $identifier = $payment !== '' ? $payment : ($pending->reference ?? '');
        $res = $this->request('POST', '/payment/v1/card-payments/3ds-complete', [
            'paymentId' => (int) $identifier,
        ], $pending->order, $pending->amount);

        if ($res instanceof Result) {
            return $res;
        }

        $data = $this->extract($res);

        return $this->verify($data, $res, $pending);
    }

    /**
     * Collect all or part of an authorized amount.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($amount === null) {
            throw new Config('Craftgate ön provizyon kapama için tutar zorunludur.');
        }

        $payment = $reference ?? $orderId;
        $res = $this->request('POST', '/payment/v1/card-payments/' . rawurlencode($payment) . '/post-auth', [
            'paidPrice' => $amount->format(),
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        $data = $this->extract($res);
        if (strtoupper(self::text($data, 'paymentStatus')) === 'SUCCESS') {
            return new Result(
                status: Status::PAID,
                order: $orderId,
                amount: $amount,
                transaction: self::text($data, 'id') ?: $payment,
                raw: $res,
            );
        }

        return $this->decline($res, $orderId, $amount);
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $payment = $reference ?? $orderId;
        $res = $this->request('POST', '/payment/v1/refunds', [
            'paymentId' => (int) $payment,
            'refundDestinationType' => 'PROVIDER',
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        $data = $this->extract($res);
        if (strtoupper(self::text($data, 'status')) === 'SUCCESS') {
            return new Result(status: Status::CANCELLED, order: $orderId, amount: $amount, raw: $res);
        }

        return $this->decline($res, $orderId, $amount);
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $payment = $reference ?? $orderId;
        $res = $this->request('POST', '/payment/v1/refunds', [
            'paymentId' => (int) $payment,
            'refundPrice' => $amount->format(),
            'refundDestinationType' => 'PROVIDER',
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        $data = $this->extract($res);
        if (strtoupper(self::text($data, 'status')) === 'SUCCESS') {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, raw: $res);
        }

        return $this->decline($res, $orderId, $amount);
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $res = $this->request('GET', '/payment/v1/card-payments/' . rawurlencode($orderId), null, $orderId);
        if ($res instanceof Result) {
            return $res;
        }

        $data = $this->extract($res);
        $status = strtoupper(self::text($data, 'paymentStatus'));
        if ($status === 'SUCCESS') {
            return new Result(
                status: Status::PAID,
                order: self::text($data, 'conversationId') ?: $orderId,
                transaction: self::text($data, 'id') ?: $orderId,
                auth: self::text($data, 'authCode') ?: null,
                raw: $res,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            raw: $res,
        );
    }

    /** Look up issuer and card details for a BIN. */
    public function bin(string $bin): Bin
    {
        $clean = preg_replace('/\D/', '', $bin) ?? '';
        $res = $this->request('GET', '/installment/v1/bins/' . rawurlencode(substr($clean, 0, 8)), null, 'bin-' . $clean);
        if ($res instanceof Result) {
            return new Bin(bin: substr($clean, 0, 6), scheme: Scheme::UNKNOWN);
        }

        $data = $this->extract($res);
        $assoc = strtoupper(self::text($data, 'cardAssociation'));
        $scheme = match ($assoc) {
            'VISA' => Scheme::VISA,
            'MASTER_CARD', 'MASTERCARD' => Scheme::MASTERCARD,
            'TROY' => Scheme::TROY,
            'AMEX' => Scheme::AMEX,
            default => Scheme::UNKNOWN,
        };

        return new Bin(
            bin: self::text($data, 'binNumber') ?: substr($clean, 0, 6),
            bankName: self::text($data, 'bankName') ?: null,
            bankCode: self::text($data, 'bankCode') ?: null,
            cardFamily: self::text($data, 'cardFamilyName') ?: null,
            cardType: strtolower(self::text($data, 'cardType')) ?: null,
            scheme: $scheme,
            commercial: (bool) ($data['commercial'] ?? false),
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
        $query = http_build_query([
            'binNumber' => $clean,
            'price' => $amount->format(),
            'currency' => $amount->currency->value,
        ]);

        $res = $this->request('GET', '/installment/v1/installments?' . $query, null, 'inst-' . $clean, $amount);
        if ($res instanceof Result) {
            return [];
        }

        $data = $this->extract($res);
        $items = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
        $options = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            /** @var array<string, mixed> $item */
            $program = self::text($item, 'cardFamilyName') ?: (self::text($item, 'bankName') ?: null);
            $prices = isset($item['installmentPrices']) && is_array($item['installmentPrices']) ? $item['installmentPrices'] : [];

            foreach ($prices as $p) {
                if (!is_array($p)) {
                    continue;
                }
                /** @var array<string, mixed> $p */
                $count = (int) self::text($p, 'installmentNumber');
                $total = self::text($p, 'totalPrice');
                $installments = self::text($p, 'installmentPrice');
                if ($count < 1 || $total === '' || $installments === '') {
                    continue;
                }

                $options[] = new Installment(
                    count: $count,
                    total: Money::of($total, $amount->currency),
                    each: Money::of($installments, $amount->currency),
                    program: $program,
                );
            }
        }

        return $options;
    }

    /**
     * Tokenize a customer's card with the provider.
     *
     * @throws Failure If the provider rejects the request or returns invalid data.
     */
    public function store(Card $card, string $customerReference): Stored
    {
        $payload = [
            'cardHolderName' => $card->holder,
            'cardNumber' => $card->number,
            'expireYear' => (string) $card->year,
            'expireMonth' => $card->mm(),
            'cardAlias' => $card->holder,
        ];

        if ($customerReference !== '') {
            $payload['cardUserKey'] = $customerReference;
        }

        $res = $this->request('POST', '/payment/v1/cards', $payload, 'card-store');
        if ($res instanceof Result) {
            throw new Failure('Craftgate kart saklama isteği tamamlanamadı.');
        }

        $data = $this->extract($res);
        $token = self::text($data, 'cardToken');
        $user = self::text($data, 'cardUserKey') ?: $customerReference;
        if ($token === '') {
            $errors = isset($res['errors']) && is_array($res['errors']) ? $res['errors'] : [];
            /** @var array<string, mixed> $errors */
            throw new Failure(self::text($errors, 'errorDescription') ?: 'Craftgate kart saklama başarısız.');
        }

        return new Stored(
            token: $token,
            customer: $user,
            last: self::text($data, 'lastFourDigits') ?: $card->last(),
            bin: self::text($data, 'binNumber') ?: $card->bin(),
            scheme: $card->scheme(),
            alias: self::text($data, 'cardAlias') ?: null,
        );
    }

    /** Remove a saved card from the customer's account. */
    public function forget(string $cardToken, string $customerReference): bool
    {
        $res = $this->request('POST', '/payment/v1/cards/delete', [
            'cardUserKey' => $customerReference,
            'cardToken' => $cardToken,
        ], 'card-delete');

        if ($res instanceof Result) {
            return false;
        }

        return !isset($res['errors']);
    }

    /**
     * Charge a stored payment method.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function recur(Request $request): Result
    {
        if ($request->token === null || $request->token === '') {
            throw new Config('Craftgate tekrarlı ödeme için cardToken zorunludur.');
        }

        $account = isset($request->meta['cardUserKey']) && is_string($request->meta['cardUserKey'])
            ? $request->meta['cardUserKey']
            : '';
        if ($account === '') {
            throw new Config('Craftgate tekrarlı ödeme için metadata["cardUserKey"] zorunludur.');
        }

        $price = $request->amount->format();
        $res = $this->request('POST', '/payment/v1/card-payments', [
            'price' => $price,
            'paidPrice' => $price,
            'walletPrice' => '0.00',
            'installment' => $request->installments > 1 ? $request->installments : 1,
            'currency' => $request->amount->currency->value,
            'paymentGroup' => 'LISTING_OR_SUBSCRIPTION',
            'conversationId' => $request->order,
            'card' => [
                'cardUserKey' => $account,
                'cardToken' => $request->token,
            ],
            'items' => [
                [
                    'externalId' => $request->order,
                    'name' => $request->description ?? ('Abonelik ' . $request->order),
                    'price' => $price,
                ],
            ],
        ], $request->order, $request->amount);

        if ($res instanceof Result) {
            return $res;
        }

        $data = $this->extract($res);
        if (strtoupper(self::text($data, 'paymentStatus')) === 'SUCCESS') {
            return new Result(
                status: Status::PAID,
                order: $request->order,
                amount: $request->amount,
                transaction: self::text($data, 'id') ?: null,
                auth: self::text($data, 'authCode') ?: null,
                raw: $res,
            );
        }

        return $this->decline($res, $request->order, $request->amount);
    }

    /** Create a checkout link for the order. */
    public function link(Request $request): Result
    {
        $res = $this->request('POST', '/craftlink/v1/products', [
            'name' => $request->description ?? ('Sipariş ' . $request->order),
            'channel' => 'API',
            'price' => $request->amount->format(),
            'currency' => $request->amount->currency->value,
            'enabledInstallments' => $request->installments > 1 ? [1, $request->installments] : [1],
            'conversationId' => $request->order,
        ], $request->order, $request->amount);

        if ($res instanceof Result) {
            return $res;
        }

        $data = $this->extract($res);
        $url = self::text($data, 'url');
        $token = self::text($data, 'token');
        if ($url !== '') {
            $pending = new Pending(
                provider: $this->provider,
                order: $request->order,
                amount: $request->amount,
                reference: $token !== '' ? $token : (self::text($data, 'id') ?: null),
            );

            return new Result(
                status: Status::ACTION,
                order: $request->order,
                amount: $request->amount,
                transaction: self::text($data, 'id') ?: null,
                pending: $pending,
                action: Action::redirect($url),
                raw: $res,
            );
        }

        return $this->decline($res, $request->order, $request->amount);
    }

    /**
     * Authenticate and parse a Craftgate event.
     *
     * @param array<string, string> $headers
     */
    public function webhook(string $payload, array $headers): Result
    {
        $sig = '';
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'x-cg-signature-v1') {
                $sig = trim($v);
                break;
            }
        }

        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new Result(
                status: Status::FAILED,
                order: 'unknown',
                error: new Error(code: Code::SIGNATURE, remote: 'INVALID_JSON'),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::FAILED,
                order: 'unknown',
                error: new Error(code: Code::SIGNATURE, remote: 'INVALID_JSON'),
            );
        }

        /** @var array<string, mixed> $decoded */
        $id = self::text($decoded, 'payloadId') ?: 'unknown';

        if (!Signer::verifyWebhook($this->webhook, $sig, $decoded)) {
            return new Result(
                status: Status::FAILED,
                order: $id,
                error: new Error(code: Code::SIGNATURE, remote: 'HASH_MISMATCH'),
            );
        }

        $status = strtoupper(self::text($decoded, 'status'));

        return new Result(
            status: $status === 'SUCCESS' ? Status::PAID : Status::DECLINED,
            order: $id,
            transaction: $id,
            raw: $decoded,
        );
    }

    /**
     * Initialize a hosted checkout session.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    private function checkout(Request $request): Result
    {
        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('Craftgate ortak ödeme sayfası için returnUrl zorunludur.');
        }

        $price = $request->amount->format();
        $res = $this->request('POST', '/payment/v1/checkout-payments/init', [
            'price' => $price,
            'paidPrice' => $price,
            'currency' => $request->amount->currency->value,
            'paymentGroup' => 'PRODUCT',
            'paymentPhase' => $request->capture ? 'AUTH' : 'PRE_AUTH',
            'conversationId' => $request->order,
            'callbackUrl' => $request->redirect,
            'items' => [
                [
                    'externalId' => $request->order,
                    'name' => $request->description ?? ('Sipariş ' . $request->order),
                    'price' => $price,
                ],
            ],
        ], $request->order, $request->amount);

        if ($res instanceof Result) {
            return $res;
        }

        $data = $this->extract($res);
        $url = self::text($data, 'pageUrl');
        $token = self::text($data, 'token');
        if ($url !== '' && $token !== '') {
            $pending = new Pending(
                provider: $this->provider,
                order: $request->order,
                amount: $request->amount,
                capture: $request->capture,
                reference: $token,
                context: ['hosted' => true],
            );

            return new Result(
                status: Status::ACTION,
                order: $request->order,
                amount: $request->amount,
                pending: $pending,
                action: Action::redirect($url),
                raw: $res,
            );
        }

        return $this->decline($res, $request->order, $request->amount);
    }

    /**
     * Resolve a hosted checkout callback.
     *
     * @param array<string, mixed> $callback
     */
    private function finish(Pending $pending, array $callback): Result
    {
        $incoming = self::text($callback, 'token');
        if ($pending->reference !== null && $incoming !== '' && $incoming !== $pending->reference) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(code: Code::SIGNATURE, remote: 'TOKEN_MISMATCH'),
            );
        }

        $token = $pending->reference ?? $incoming;
        $res = $this->request('GET', '/payment/v1/checkout-payments/' . rawurlencode($token), null, $pending->order, $pending->amount);
        if ($res instanceof Result) {
            return $res;
        }

        $data = $this->extract($res);

        return $this->verify($data, $res, $pending);
    }

    /**
     * Validate the completed payment against its pending state.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $raw
     */
    private function verify(array $data, array $raw, Pending $pending): Result
    {
        $conversation = self::text($data, 'conversationId');
        $paid = self::text($data, 'paidPrice');
        $currency = self::text($data, 'currency');

        if (
            ($conversation !== '' && $conversation !== $pending->order)
            || ($paid !== '' && Money::of($paid, $pending->amount->currency)->amount !== $pending->amount->amount)
            || ($currency !== '' && strtoupper($currency) !== $pending->amount->currency->value)
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'Craftgate yanıtındaki sipariş, tutar veya para birimi uyuşmuyor.',
                ),
                raw: $raw,
            );
        }

        if (strtoupper(self::text($data, 'paymentStatus')) === 'SUCCESS') {
            return new Result(
                status: $pending->capture ? Status::PAID : Status::AUTHORIZED,
                order: $pending->order,
                amount: $pending->amount,
                transaction: self::text($data, 'id') ?: null,
                auth: self::text($data, 'authCode') ?: null,
                raw: $raw,
            );
        }

        return $this->decline($raw, $pending->order, $pending->amount);
    }

    /**
     * Map provider errors to a declined payment.
     *
     * @param array<string, mixed> $res
     */
    private function decline(array $res, string $order, ?Money $amount = null): Result
    {
        $errors = isset($res['errors']) && is_array($res['errors']) ? $res['errors'] : [];
        /** @var array<string, mixed> $errors */
        $code = self::text($errors, 'errorCode') ?: self::text($res, 'errorCode');
        $msg = self::text($errors, 'errorDescription') ?: (self::text($res, 'errorDescription') ?: null);

        return new Result(
            status: Status::DECLINED,
            order: $order,
            amount: $amount,
            error: Codes::map($code !== '' ? $code : null, $msg),
            raw: $res,
        );
    }

    /**
     * Extract the payment data from the response envelope.
     *
     * @param array<string, mixed> $res
     * @return array<string, mixed>
     */
    private function extract(array $res): array
    {
        if (isset($res['data']) && is_array($res['data'])) {
            /** @var array<string, mixed> $data */
            $data = $res['data'];

            return $data;
        }

        return $res;
    }

    /**
     * Send an authenticated API request.
     *
     * @param non-empty-string $method
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>|Result
     */
    private function request(string $method, string $path, ?array $payload, string $order, ?Money $amount = null): array|Result
    {
        $json = $payload !== null ? json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : '';
        $rnd = bin2hex(random_bytes(16));
        $signature = Signer::requestSignature($this->base, $path, $this->key, $this->secret, $rnd, $json);

        try {
            $response = $this->transport->send(new Http\Request(
                method: $method,
                url: $this->base . '/' . ltrim($path, '/'),
                headers: [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json; charset=utf-8',
                    'x-api-key' => $this->key,
                    'x-rnd-key' => $rnd,
                    'x-auth-version' => 'v1',
                    'x-signature' => $signature,
                ],
                body: $json,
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Craftgate JSON yanıtı ayrıştırılamadı.'),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Craftgate yanıtı geçersiz.'),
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
