<?php

declare(strict_types=1);

namespace Vpos\Driver\Akbank;

use DateTimeImmutable;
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
 * Processes payments through Akbank.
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
    private const string VERSION = '1.00';
    private const string SUCCESS = 'VPS-0000';

    private readonly string $merchant;
    private readonly string $terminal;
    private readonly string $secret;
    private readonly string $model;
    private readonly bool $partial;
    private readonly string $api;
    private readonly string $secure;
    private readonly string $hosted;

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
        $this->merchant = $settings->string('merchant.safe.id');
        $this->terminal = $settings->string('terminal.safe.id');
        $this->secret = $settings->string('secret.key');
        $model = $settings->value('payment.model');
        $this->model = is_string($model) && $model !== ''
            ? strtoupper($model)
            : '3D';
        $this->partial = $settings->enabled('secure.partial');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
        $this->secure = $endpoints->require('3d');
        $this->hosted = $endpoints->optional('hosted') ?? $this->secure;
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'akbank',
            fields: [
                new Field('merchantSafeId', 'Merchant Safe ID', required: true, path: 'merchant.safe.id'),
                new Field('terminalSafeId', 'Terminal Safe ID', required: true, path: 'terminal.safe.id'),
                new Field('secretKey', 'Gizli Anahtar (Secret Key)', required: true, secret: true, path: 'secret.key'),
                new Field('paymentModel', '3D Modeli (3D, 3D_PAY, 3D_PAY_HOSTING)', required: false, default: '3D', path: 'payment.model'),
                new Field('allowHalf3D', 'Yarım 3D (mdStatus 2,3,4) Kabulü', required: false, type: 'bool', default: false, path: 'secure.partial'),
            ],
            capabilities: [
                Capability::THREEDS,
                Capability::THREEDPAY,
                Capability::THREEDHOST,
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
        if (!$request->secure && !$request->hosted) {
            return $this->direct($request);
        }

        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('Akbank 3D ödeme için returnUrl zorunludur.');
        }

        $model = $request->hosted ? '3D_PAY_HOSTING' : $this->model;
        if (!$request->hosted && $request->card === null) {
            throw new Config('Akbank 3D ödeme için kart bilgisi zorunludur.');
        }

        $nonce = strtoupper(bin2hex(random_bytes(64)));
        $timestamp = (new DateTimeImmutable())->format('Y-m-d\TH:i:s.v');
        $code = $request->capture ? '3000' : '3004';
        $lang = strtoupper($request->locale) === 'EN' ? 'EN' : 'TR';

        $inputs = [
            'paymentModel' => $model,
            'txnCode' => $code,
            'merchantSafeId' => $this->merchant,
            'terminalSafeId' => $this->terminal,
            'orderId' => $request->order,
            'lang' => $lang,
            'amount' => $request->amount->format(),
            'currencyCode' => $request->amount->currency->numeric(),
            'installCount' => (string) $request->installments,
            'okUrl' => $request->redirect,
            'failUrl' => $request->cancel ?? $request->redirect,
            'randomNumber' => $nonce,
            'requestDateTime' => $timestamp,
        ];

        if ($request->card !== null && !$request->hosted) {
            $inputs['creditCard'] = $request->card->number;
            $inputs['expiredDate'] = $request->card->mm() . $request->card->yy();
            $inputs['cvv'] = $request->card->cvv;
        }

        $inputs['hash'] = Signer::hash3DForm($inputs, $this->secret);

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            context: [
                'model' => $model,
                'installments' => $request->installments,
                'ip' => $request->ip ?? '127.0.0.1',
            ],
        );

        $target = $request->hosted ? $this->hosted : $this->secure;

        return new Result(
            status: Status::ACTION,
            order: $request->order,
            amount: $request->amount,
            pending: $pending,
            action: Action::post($target, $inputs),
        );
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        if (!Signer::verifyCallback($callback, $this->secret)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'HASH_MISMATCH',
                    detail: 'Akbank 3D callback signature verification failed.',
                ),
            );
        }

        if (!$this->matches($pending, $callback)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'Callback orderId, amount, or currencyCode does not match Pending.',
                ),
            );
        }

        $authentication = self::text($callback, 'mdStatus');
        if (!$this->accepted($authentication)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication !== '' ? $authentication : null,
                    detail: self::text($callback, 'responseMessage') ?: 'Akbank 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $model = $pending->context['model'] ?? $pending->context['paymentModel'] ?? null;
        $model = is_string($model) ? $model : $this->model;

        if ($model === '3D_PAY' || $model === '3D_PAY_HOSTING') {
            $code = self::text($callback, 'responseCode');
            $host = self::text($callback, 'hostResponseCode');
            if ($code === self::SUCCESS) {
                return new Result(
                    status: $pending->capture ? Status::PAID : Status::AUTHORIZED,
                    order: $pending->order,
                    amount: $pending->amount,
                    transaction: self::text($callback, 'rrn') ?: null,
                    auth: self::text($callback, 'authCode') ?: null,
                    reference: self::text($callback, 'rrn') ?: null,
                    raw: $callback,
                );
            }

            return new Result(
                status: Status::DECLINED,
                order: $pending->order,
                amount: $pending->amount,
                error: Codes::map($code, $host, self::text($callback, 'hostMessage') ?: self::text($callback, 'responseMessage')),
                raw: $callback,
            );
        }

        $installments = isset($pending->context['installments']) && is_int($pending->context['installments'])
            ? $pending->context['installments']
            : 1;
        $ip = isset($pending->context['ip']) && is_string($pending->context['ip'])
            ? $pending->context['ip']
            : '127.0.0.1';

        $payload = [
            'version' => self::VERSION,
            'txnCode' => $pending->capture ? '1000' : '1004',
            'requestDateTime' => (new DateTimeImmutable())->format('Y-m-d\TH:i:s.v'),
            'randomNumber' => strtoupper(bin2hex(random_bytes(64))),
            'terminal' => [
                'merchantSafeId' => $this->merchant,
                'terminalSafeId' => $this->terminal,
            ],
            'order' => [
                'orderId' => $pending->order,
            ],
            'transaction' => [
                'amount' => $pending->amount->format(),
                'currencyCode' => (int) $pending->amount->currency->numeric(),
                'motoInd' => 0,
                'installCount' => $installments,
            ],
            'secureTransaction' => [
                'secureId' => self::text($callback, 'secureId'),
                'secureEcomInd' => self::text($callback, 'secureEcomInd'),
                'secureData' => self::text($callback, 'secureData'),
                'secureMd' => self::text($callback, 'secureMd'),
            ],
            'customer' => [
                'ipAddress' => $ip,
            ],
        ];

        return $this->send(
            $payload,
            $pending->order,
            $pending->amount,
            $pending->capture ? Status::PAID : Status::AUTHORIZED,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $payload = [
            'version' => self::VERSION,
            'txnCode' => '1010',
            'requestDateTime' => (new DateTimeImmutable())->format('Y-m-d\TH:i:s.v'),
            'randomNumber' => strtoupper(bin2hex(random_bytes(64))),
            'terminal' => [
                'merchantSafeId' => $this->merchant,
                'terminalSafeId' => $this->terminal,
            ],
            'order' => [
                'orderId' => $orderId,
            ],
        ];

        $data = $this->json('transaction/process', $payload, $orderId);
        if ($data instanceof Result) {
            return $data;
        }

        $code = self::text($data, 'responseCode');
        if ($code !== self::SUCCESS) {
            return new Result(
                status: $code === '' ? Status::UNKNOWN : Status::FAILED,
                order: $orderId,
                error: Codes::map($code, self::text($data, 'hostResponseCode'), self::text($data, 'responseMessage')),
                raw: $data,
            );
        }

        $transactions = isset($data['txnDetailList']) && is_array($data['txnDetailList']) ? $data['txnDetailList'] : [];
        $last = $transactions !== [] && is_array($transactions[0]) ? $transactions[0] : [];
        $state = strtoupper(self::text($last, 'txnStatus'));

        $status = match ($state) {
            'N', 'S', 'APPROVED' => Status::PAID,
            'C', 'V', 'VOIDED' => Status::CANCELLED,
            'R', 'REFUNDED' => Status::REFUNDED,
            default => Status::UNKNOWN,
        };

        return new Result(
            status: $status,
            order: $orderId,
            transaction: self::text($last, 'rrn') ?: null,
            auth: self::text($last, 'authCode') ?: null,
            reference: self::text($last, 'rrn') ?: null,
            raw: $data,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $payload = [
            'version' => self::VERSION,
            'txnCode' => '1003',
            'requestDateTime' => (new DateTimeImmutable())->format('Y-m-d\TH:i:s.v'),
            'randomNumber' => strtoupper(bin2hex(random_bytes(64))),
            'terminal' => [
                'merchantSafeId' => $this->merchant,
                'terminalSafeId' => $this->terminal,
            ],
            'order' => [
                'orderId' => $orderId,
            ],
        ];

        return $this->send($payload, $orderId, $amount, Status::CANCELLED);
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $payload = [
            'version' => self::VERSION,
            'txnCode' => '1002',
            'requestDateTime' => (new DateTimeImmutable())->format('Y-m-d\TH:i:s.v'),
            'randomNumber' => strtoupper(bin2hex(random_bytes(64))),
            'terminal' => [
                'merchantSafeId' => $this->merchant,
                'terminalSafeId' => $this->terminal,
            ],
            'order' => [
                'orderId' => $orderId,
            ],
            'transaction' => [
                'amount' => $amount->format(),
                'currencyCode' => (int) $amount->currency->numeric(),
            ],
        ];

        return $this->send($payload, $orderId, $amount, Status::REFUNDED);
    }

    /**
     * Collect all or part of an authorized amount.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($amount === null) {
            throw new Config('Akbank ön provizyon kapama (1005) için tutar zorunludur.');
        }

        $payload = [
            'version' => self::VERSION,
            'txnCode' => '1005',
            'requestDateTime' => (new DateTimeImmutable())->format('Y-m-d\TH:i:s.v'),
            'randomNumber' => strtoupper(bin2hex(random_bytes(64))),
            'terminal' => [
                'merchantSafeId' => $this->merchant,
                'terminalSafeId' => $this->terminal,
            ],
            'order' => [
                'orderId' => $orderId,
            ],
            'transaction' => [
                'amount' => $amount->format(),
                'currencyCode' => (int) $amount->currency->numeric(),
            ],
            'customer' => [
                'ipAddress' => '127.0.0.1',
            ],
        ];

        return $this->send($payload, $orderId, $amount, Status::PAID);
    }

    /**
     * Submit a payment without a 3D Secure challenge.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    private function direct(Request $request): Result
    {
        if ($request->card === null) {
            throw new Config('Akbank Non-3D ödeme için kart bilgisi zorunludur.');
        }

        $payload = [
            'version' => self::VERSION,
            'txnCode' => $request->capture ? '1000' : '1004',
            'requestDateTime' => (new DateTimeImmutable())->format('Y-m-d\TH:i:s.v'),
            'randomNumber' => strtoupper(bin2hex(random_bytes(64))),
            'terminal' => [
                'merchantSafeId' => $this->merchant,
                'terminalSafeId' => $this->terminal,
            ],
            'card' => [
                'cardNumber' => $request->card->number,
                'cvv2' => $request->card->cvv,
                'expireDate' => $request->card->mm() . $request->card->yy(),
            ],
            'order' => [
                'orderId' => $request->order,
            ],
            'transaction' => [
                'amount' => $request->amount->format(),
                'currencyCode' => (int) $request->amount->currency->numeric(),
                'motoInd' => 0,
                'installCount' => $request->installments,
            ],
            'customer' => [
                'ipAddress' => $request->ip ?? '127.0.0.1',
            ],
        ];

        return $this->send(
            $payload,
            $request->order,
            $request->amount,
            $request->capture ? Status::PAID : Status::AUTHORIZED,
        );
    }

    /**
     * Submit the transaction and map its outcome.
     *
     * @param array<string, mixed> $payload
     */
    private function send(
        array $payload,
        string $order,
        ?Money $amount,
        Status $success,
    ): Result {
        $data = $this->json('transaction/process', $payload, $order, $amount);
        if ($data instanceof Result) {
            return $data;
        }

        $code = self::text($data, 'responseCode');
        $host = self::text($data, 'hostResponseCode');
        $message = self::text($data, 'hostMessage') ?: self::text($data, 'responseMessage');

        if ($code === self::SUCCESS) {
            $tx = isset($data['transaction']) && is_array($data['transaction']) ? $data['transaction'] : [];

            return new Result(
                status: $success,
                order: $order,
                amount: $amount,
                transaction: self::text($tx, 'rrn') ?: null,
                auth: self::text($tx, 'authCode') ?: null,
                reference: self::text($tx, 'rrn') ?: null,
                raw: $data,
            );
        }

        if ($code !== '' || $host !== '') {
            $error = Codes::map($code, $host, $message !== '' ? $message : null);

            return new Result(
                status: $error->code === Code::CONFIG || $error->code === Code::SIGNATURE
                    ? Status::FAILED
                    : Status::DECLINED,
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
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan Akbank yanıtı.'),
            raw: $data,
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
        $signature = Signer::hashBody($body, $this->secret);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . '/' . ltrim($path, '/'),
                headers: [
                    'Content-Type' => 'application/json',
                    'auth-hash' => $signature,
                ],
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
                    detail: 'Akbank JSON yanıtı ayrıştırılamadı.',
                ),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Akbank yanıtı geçersiz.'),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Compare callback details with the pending payment.
     *
     * @param array<string, mixed> $callback
     */
    private function matches(Pending $pending, array $callback): bool
    {
        $order = self::text($callback, 'orderId');
        $received = self::text($callback, 'amount');
        $currency = self::text($callback, 'currencyCode');

        if ($order !== $pending->order) {
            return false;
        }

        if ($currency !== '' && $currency !== $pending->amount->currency->numeric()) {
            return false;
        }

        try {
            $parsed = Money::of($received, $pending->amount->currency);
        } catch (InvalidArgumentException) {
            return false;
        }

        return $parsed->equals($pending->amount);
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
