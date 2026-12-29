<?php

declare(strict_types=1);

namespace Vpos\Driver\Iyzico;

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
use Vpos\Enum\Scheme;
use Vpos\Enum\Status;
use Vpos\Failure\Config;
use Vpos\Failure\Transport as Network;
use Vpos\Http;
use Vpos\Payment\Action;
use Vpos\Payment\Bin;
use Vpos\Payment\Error;
use Vpos\Payment\Installment;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;

/**
 * Processes payments through iyzico.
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
    Contract\Card\Bin,
    Contract\Card\Installment
{
    private readonly string $key;
    private readonly string $secret;
    private readonly bool $partial;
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
        $this->partial = $settings->enabled('secure.partial');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->base = rtrim($endpoints->require('api'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'iyzico',
            fields: [
                new Field('apiKey', 'API Anahtarı (apiKey)', required: true, path: 'api.key'),
                new Field('secretKey', 'Gizli Anahtar (secretKey)', required: true, secret: true, path: 'secret.key'),
                new Field('allowHalf3D', 'Yarım 3D (mdStatus 2,3,4) Kabulü', required: false, type: 'bool', default: false, path: 'secure.partial'),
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
            ],
            currencies: [
                Currency::TRY,
                Currency::USD,
                Currency::EUR,
                Currency::GBP,
                Currency::JPY,
                Currency::RUB,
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

        if (!$request->secure) {
            return $this->direct($request);
        }

        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('iyzico 3D ödeme için returnUrl zorunludur.');
        }

        if ($request->card === null) {
            throw new Config('iyzico 3D ödeme için kart bilgisi zorunludur.');
        }

        $path = $request->capture ? '/payment/3dsecure/initialize' : '/payment/3dsecure/initialize/preauth';
        $payload = $this->payload($request, card: true, callback: true);

        $data = $this->json($path, $payload, $request->order, $request->amount);
        if ($data instanceof Result) {
            return $data;
        }

        $status = self::text($data, 'status');
        if ($status !== 'success') {
            return $this->failure($data, $request->order, $request->amount);
        }

        $encoded = self::text($data, 'threeDSHtmlContent');
        $decoded = $encoded !== '' ? base64_decode($encoded, true) : false;
        if (!is_string($decoded) || $decoded === '') {
            return new Result(
                status: Status::UNKNOWN,
                order: $request->order,
                amount: $request->amount,
                error: new Error(
                    code: Code::UNAVAILABLE,
                    detail: 'iyzico 3D HTML içeriği eksik veya bozuk.',
                ),
                raw: $data,
            );
        }

        $payment = self::text($data, 'paymentId');

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            reference: $payment !== '' ? $payment : null,
            context: [
                'hosted' => false,
                'language' => $request->locale,
            ],
        );

        return new Result(
            status: Status::ACTION,
            order: $request->order,
            amount: $request->amount,
            transaction: $payment !== '' ? $payment : null,
            pending: $pending,
            action: Action::html($decoded),
            raw: $data,
        );
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        $hosted = isset($pending->context['hosted']) && $pending->context['hosted'] === true;
        if ($hosted) {
            return $this->finish($pending, $callback);
        }

        if (!Signer::verify3DCallback($callback, $this->secret)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'SIGNATURE_MISMATCH',
                    detail: 'iyzico 3D callback signature verification failed.',
                ),
            );
        }

        $conversation = self::text($callback, 'conversationId');
        $payment = self::text($callback, 'paymentId');
        if ($conversation !== $pending->order) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'ORDER_MISMATCH',
                    detail: 'Callback conversationId does not match Pending orderId.',
                ),
            );
        }

        if ($pending->reference !== null && $payment !== '' && $payment !== $pending->reference) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYMENT_ID_MISMATCH',
                    detail: 'Callback paymentId does not match Pending reference.',
                ),
            );
        }

        $verification = self::text($callback, 'mdStatus');
        $status = self::text($callback, 'status');
        if ($status !== 'success' || !$this->accepted($verification)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $verification !== '' ? $verification : null,
                    detail: 'iyzico 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $locale = isset($pending->context['language']) && is_string($pending->context['language'])
            ? $pending->context['language']
            : 'tr';

        $authentication = [
            'locale' => $locale,
            'conversationId' => $pending->order,
            'paymentId' => $payment !== '' ? $payment : (string) ($pending->reference ?? ''),
            'paidPrice' => $pending->amount->format(),
            'basketId' => $pending->order,
            'currency' => $pending->amount->currency->value,
        ];

        $data = $this->json('/payment/v2/3dsecure/auth', $authentication, $pending->order, $pending->amount);
        if ($data instanceof Result) {
            return $data;
        }

        return $this->payment($data, $pending->order, $pending->amount, $pending->capture);
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $payload = [
            'locale' => 'tr',
            'conversationId' => $orderId,
            'paymentConversationId' => $orderId,
        ];

        $data = $this->json('/payment/detail', $payload, $orderId);
        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'status') !== 'success') {
            return $this->failure($data, $orderId, null);
        }

        $outcome = strtoupper(self::text($data, 'paymentStatus'));
        $status = match ($outcome) {
            'SUCCESS' => Status::PAID,
            'CALLBACK_THREEDS', 'INIT_THREEDS' => Status::PENDING,
            'FAILURE' => Status::DECLINED,
            default => Status::UNKNOWN,
        };

        $payment = self::text($data, 'paymentId');
        $authorization = self::text($data, 'authCode');
        $reference = self::text($data, 'hostReference');

        return new Result(
            status: $status,
            order: $orderId,
            transaction: $payment !== '' ? $payment : null,
            auth: $authorization !== '' ? $authorization : null,
            reference: $reference !== '' ? $reference : null,
            raw: $data,
        );
    }

    /**
     * Void the original transaction.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($reference === null || trim($reference) === '') {
            throw new Config('iyzico iptal işlemi için paymentId (reference) zorunludur.');
        }

        $payload = [
            'locale' => 'tr',
            'conversationId' => $orderId,
            'paymentId' => $reference,
            'ip' => '127.0.0.1',
        ];

        $data = $this->json('/payment/cancel', $payload, $orderId, $amount);
        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'status') === 'success') {
            return new Result(
                status: Status::CANCELLED,
                order: $orderId,
                amount: $amount,
                transaction: self::text($data, 'paymentId') ?: $reference,
                raw: $data,
            );
        }

        return $this->failure($data, $orderId, $amount);
    }

    /**
     * Return the requested amount to the payer.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        if ($reference === null || trim($reference) === '') {
            throw new Config('iyzico iade işlemi için paymentId (reference) zorunludur.');
        }

        $payload = [
            'locale' => 'tr',
            'conversationId' => $orderId,
            'paymentId' => $reference,
            'price' => $amount->format(),
            'currency' => $amount->currency->value,
            'ip' => '127.0.0.1',
        ];

        $data = $this->json('/v2/payment/refund', $payload, $orderId, $amount);
        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'status') === 'success') {
            return new Result(
                status: Status::REFUNDED,
                order: $orderId,
                amount: $amount,
                transaction: self::text($data, 'paymentId') ?: $reference,
                raw: $data,
            );
        }

        return $this->failure($data, $orderId, $amount);
    }

    /**
     * Collect all or part of an authorized amount.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($reference === null || trim($reference) === '') {
            throw new Config('iyzico ön provizyon kapama (postauth) için paymentId (reference) zorunludur.');
        }

        if ($amount === null) {
            throw new Config('iyzico ön provizyon kapama için tutar zorunludur.');
        }

        $payload = [
            'locale' => 'tr',
            'conversationId' => $orderId,
            'paymentId' => $reference,
            'paidPrice' => $amount->format(),
            'currency' => $amount->currency->value,
            'ip' => '127.0.0.1',
        ];

        $data = $this->json('/payment/postauth', $payload, $orderId, $amount);
        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'status') === 'success') {
            return new Result(
                status: Status::PAID,
                order: $orderId,
                amount: $amount,
                transaction: self::text($data, 'paymentId') ?: $reference,
                auth: self::text($data, 'authCode') ?: null,
                reference: self::text($data, 'hostReference') ?: null,
                raw: $data,
            );
        }

        return $this->failure($data, $orderId, $amount);
    }

    /**
     * List available installment plans for the BIN and amount.
     *
     * @return list<\Vpos\Payment\Installment>
     */
    public function installments(string $bin, Money $amount): array
    {
        $digits = preg_replace('/\D+/', '', $bin) ?? '';
        $bin6 = substr($digits, 0, 6);
        if (strlen($bin6) < 6) {
            return [];
        }

        $data = $this->json('/payment/iyzipos/installment', [
            'locale' => 'tr',
            'conversationId' => 'inst-' . $bin6,
            'binNumber' => $bin6,
            'price' => $amount->format(),
        ], 'inst-' . $bin6, $amount);

        if ($data instanceof Result || self::text($data, 'status') !== 'success') {
            return [];
        }

        $details = isset($data['installmentDetails']) && is_array($data['installmentDetails']) ? $data['installmentDetails'] : [];
        $options = [];

        foreach ($details as $detail) {
            if (!is_array($detail)) {
                continue;
            }
            /** @var array<string, mixed> $detail */
            $program = self::text($detail, 'cardFamilyName') ?: (self::text($detail, 'bankName') ?: null);
            $prices = isset($detail['installmentPrices']) && is_array($detail['installmentPrices']) ? $detail['installmentPrices'] : [];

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

    /** Look up issuer and card details for a BIN. */
    public function bin(string $bin): ?Bin
    {
        $digits = preg_replace('/\D+/', '', $bin) ?? '';
        $bin6 = substr($digits, 0, 6);
        if (strlen($bin6) < 6) {
            return null;
        }

        $data = $this->json('/payment/bin/check', [
            'locale' => 'tr',
            'conversationId' => 'bin-' . $bin6,
            'binNumber' => $bin6,
        ], 'bin-' . $bin6);

        if ($data instanceof Result || self::text($data, 'status') !== 'success') {
            return null;
        }

        $scheme = match (strtoupper(self::text($data, 'cardAssociation'))) {
            'TROY' => Scheme::TROY,
            'VISA' => Scheme::VISA,
            'MASTER_CARD' => Scheme::MASTERCARD,
            'AMERICAN_EXPRESS' => Scheme::AMEX,
            default => Scheme::UNKNOWN,
        };

        return new Bin(
            bin: $bin6,
            bankName: self::text($data, 'bankName') ?: null,
            bankCode: self::text($data, 'bankCode') ?: null,
            cardFamily: self::text($data, 'cardFamily') ?: null,
            cardType: self::text($data, 'cardType') ?: null,
            scheme: $scheme,
            commercial: (int) (self::text($data, 'commercial') ?: '0') === 1,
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
            throw new Config('iyzico barındırılan ödeme sayfası için returnUrl zorunludur.');
        }

        $path = $request->capture
            ? '/payment/iyzipos/checkoutform/initialize/auth/ecom'
            : '/payment/iyzipos/checkoutform/initialize/preauth/ecom';

        $payload = $this->payload($request, card: false, callback: true);
        $payload['forceThreeDS'] = 1;

        $data = $this->json($path, $payload, $request->order, $request->amount);
        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'status') !== 'success') {
            return $this->failure($data, $request->order, $request->amount);
        }

        $token = self::text($data, 'token');
        $url = self::text($data, 'paymentPageUrl');
        $form = self::text($data, 'checkoutFormContent');

        if ($token === '' || ($url === '' && $form === '')) {
            return new Result(
                status: Status::UNKNOWN,
                order: $request->order,
                amount: $request->amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'iyzico CheckoutForm yanıtı eksik.'),
                raw: $data,
            );
        }

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            reference: $token,
            context: [
                'hosted' => true,
                'language' => $request->locale,
            ],
        );

        return new Result(
            status: Status::ACTION,
            order: $request->order,
            amount: $request->amount,
            pending: $pending,
            action: $url !== '' ? Action::redirect($url) : Action::html($form),
            raw: $data,
        );
    }

    /**
     * Resolve a hosted checkout callback.
     *
     * @param array<string, mixed> $callback
     */
    private function finish(Pending $pending, array $callback): Result
    {
        $token = self::text($callback, 'token');
        if ($token === '' || ($pending->reference !== null && $token !== $pending->reference)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'TOKEN_MISMATCH',
                    detail: 'CheckoutForm token does not match Pending.',
                ),
            );
        }

        $data = $this->json('/payment/iyzipos/checkoutform/auth/ecom/detail', [
            'locale' => isset($pending->context['language']) && is_string($pending->context['language']) ? $pending->context['language'] : 'tr',
            'conversationId' => $pending->order,
            'token' => $token,
        ], $pending->order, $pending->amount);

        if ($data instanceof Result) {
            return $data;
        }

        return $this->payment($data, $pending->order, $pending->amount, $pending->capture);
    }

    /**
     * Submit a payment without a 3D Secure challenge.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    private function direct(Request $request): Result
    {
        if ($request->card === null) {
            throw new Config('iyzico Non-3D ödeme için kart bilgisi zorunludur.');
        }

        $path = $request->capture ? '/payment/auth' : '/payment/preauth';
        $payload = $this->payload($request, card: true, callback: false);

        $data = $this->json($path, $payload, $request->order, $request->amount);
        if ($data instanceof Result) {
            return $data;
        }

        return $this->payment($data, $request->order, $request->amount, $request->capture);
    }

    /**
     * Build the payment fields for the selected checkout flow.
     *
     * @return array<string, mixed>
     */
    private function payload(Request $request, bool $card, bool $callback): array
    {
        $names = explode(' ', trim($request->name ?? 'Musteri Kullanici'), 2);
        $first = $names[0] !== '' ? $names[0] : 'Musteri';
        $last = isset($names[1]) && $names[1] !== '' ? $names[1] : $first;
        $ip = $request->ip ?? '127.0.0.1';

        $buyer = isset($request->meta['buyer']) && is_array($request->meta['buyer'])
            ? $request->meta['buyer']
            : [
                'id' => 'BY-' . $request->order,
                'name' => $first,
                'surname' => $last,
                'identityNumber' => '11111111111',
                'email' => $request->email ?? 'musteri@example.com',
                'gsmNumber' => $request->phone ?? '+905000000000',
                'registrationAddress' => 'Istanbul',
                'city' => 'Istanbul',
                'country' => 'Turkey',
                'zipCode' => '34000',
                'ip' => $ip,
            ];

        $address = [
            'contactName' => $first . ' ' . $last,
            'city' => 'Istanbul',
            'country' => 'Turkey',
            'address' => 'Istanbul',
            'zipCode' => '34000',
        ];

        $shipping = isset($request->meta['shippingAddress']) && is_array($request->meta['shippingAddress'])
            ? $request->meta['shippingAddress']
            : $address;

        $billing = isset($request->meta['billingAddress']) && is_array($request->meta['billingAddress'])
            ? $request->meta['billingAddress']
            : $address;

        $items = isset($request->meta['basketItems']) && is_array($request->meta['basketItems'])
            ? $request->meta['basketItems']
            : [
                [
                    'id' => $request->order,
                    'name' => $request->description ?? ('Sipariş ' . $request->order),
                    'category1' => 'Genel',
                    'itemType' => 'VIRTUAL',
                    'price' => $request->amount->format(),
                ],
            ];

        $payload = [
            'locale' => $request->locale,
            'conversationId' => $request->order,
            'basketId' => $request->order,
            'price' => $request->amount->format(),
            'paidPrice' => $request->amount->format(),
            'currency' => $request->amount->currency->value,
            'paymentGroup' => 'PRODUCT',
            'buyer' => $buyer,
            'shippingAddress' => $shipping,
            'billingAddress' => $billing,
            'basketItems' => $items,
        ];

        if ($card && $request->card !== null) {
            $payload['paymentChannel'] = 'WEB';
            $payload['installment'] = $request->installments;
            $payload['paymentCard'] = [
                'cardHolderName' => $request->card->holder !== '' ? $request->card->holder : ($first . ' ' . $last),
                'cardNumber' => $request->card->number,
                'expireMonth' => $request->card->mm(),
                'expireYear' => (string) $request->card->year,
                'cvc' => $request->card->cvv,
                'registerCard' => 0,
            ];
        }

        if ($callback && $request->redirect !== null) {
            $payload['callbackUrl'] = $request->redirect;
        }

        return $payload;
    }

    /**
     * Normalize the payment status, amount and identifiers.
     *
     * @param array<string, mixed> $data
     */
    private function payment(array $data, string $order, Money $expected, bool $capture): Result
    {
        $status = self::text($data, 'status');
        if ($status === 'success') {
            $conversation = self::text($data, 'conversationId');
            $currency = self::text($data, 'currency');
            $price = self::text($data, 'paidPrice');

            if ($conversation !== '' && $conversation !== $order) {
                return $this->mismatch($order, $expected, 'Response conversationId mismatch.', $data);
            }

            if ($currency !== '' && strtoupper($currency) !== $expected->currency->value) {
                return $this->mismatch($order, $expected, 'Response currency mismatch.', $data);
            }

            if ($price !== '') {
                try {
                    $paid = Money::of($price, $expected->currency);
                    if (!$paid->equals($expected)) {
                        return $this->mismatch($order, $expected, 'Response paidPrice mismatch.', $data);
                    }
                } catch (InvalidArgumentException) {
                    return $this->mismatch($order, $expected, 'Response paidPrice format invalid.', $data);
                }
            }

            return new Result(
                status: $capture ? Status::PAID : Status::AUTHORIZED,
                order: $order,
                amount: $expected,
                transaction: self::text($data, 'paymentId') ?: null,
                auth: self::text($data, 'authCode') ?: null,
                reference: self::text($data, 'hostReference') ?: (self::text($data, 'paymentId') ?: null),
                raw: $data,
            );
        }

        if ($status === 'failure') {
            return $this->failure($data, $order, $expected);
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $order,
            amount: $expected,
            error: new Error(
                code: Code::UNAVAILABLE,
                detail: 'Tanınmayan iyzico yanıtı.',
            ),
            raw: $data,
        );
    }

    /**
     * Convert an iyzico error response to a payment result.
     *
     * @param array<string, mixed> $data
     */
    private function failure(array $data, string $order, ?Money $amount): Result
    {
        $code = self::text($data, 'errorCode');
        $group = self::text($data, 'errorGroup');
        $message = self::text($data, 'errorMessage');

        $error = Codes::map(
            $code !== '' ? $code : null,
            $group !== '' ? $group : null,
            $message !== '' ? $message : null,
        );

        $status = match ($error->code) {
            Code::CONFIG, Code::SIGNATURE, Code::THREEDS => Status::FAILED,
            default => Status::DECLINED,
        };

        return new Result(
            status: $status,
            order: $order,
            amount: $amount,
            error: $error,
            raw: $data,
        );
    }

    /**
     * Return a failure for inconsistent payment details.
     *
     * @param array<string, mixed> $raw
     */
    private function mismatch(string $order, Money $amount, string $message, array $raw): Result
    {
        return new Result(
            status: Status::FAILED,
            order: $order,
            amount: $amount,
            error: new Error(
                code: Code::SIGNATURE,
                remote: 'PAYLOAD_MISMATCH',
                detail: $message,
            ),
            raw: $raw,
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
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $nonce = bin2hex(random_bytes(12));
        $authorization = Signer::authorizationHeader($this->key, $this->secret, $path, $body, $nonce);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->base . $path,
                headers: [
                    'Authorization' => $authorization,
                    'x-iyzi-rnd' => $nonce,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                body: $body,
            ));
        } catch (Network $e) {
            if ($e->timeout || $e->sent) {
                return new Result(
                    status: Status::UNKNOWN,
                    order: $order,
                    amount: $amount,
                    error: new Error(
                        code: Code::UNAVAILABLE,
                        detail: $e->getMessage(),
                    ),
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
                    detail: 'iyzico JSON yanıtı ayrıştırılamadı.',
                ),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(
                    code: Code::UNAVAILABLE,
                    detail: 'iyzico JSON yanıtı nesne biçiminde değil.',
                ),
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
     * @param array<string, mixed> $data
     */
    private static function text(array $data, string $key): string
    {
        return isset($data[$key]) && is_scalar($data[$key]) ? trim((string) $data[$key]) : '';
    }
}
