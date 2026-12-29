<?php

declare(strict_types=1);

namespace Vpos\Driver\Nestpay;

use InvalidArgumentException;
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
use Vpos\Support\Xml;

/**
 * Processes payments through Nestpay.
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
    private readonly string $key;
    private readonly string $model;
    private readonly bool $partial;
    private readonly string $api;
    private readonly string $secure;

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
        $this->username = $settings->string('username');
        $this->password = $settings->string('password');
        $this->key = $settings->string('store.key');
        $model = $settings->value('store.type');
        $this->model = is_string($model) && $model !== ''
            ? $model
            : '3d';
        $this->partial = $settings->enabled('secure.partial');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = $endpoints->require('api');
        $this->secure = $endpoints->require('3d');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'nestpay',
            fields: [
                new Field('clientId', 'Mağaza / Client ID', required: true, path: 'client.id'),
                new Field('username', 'API Kullanıcı Adı', required: true),
                new Field('password', 'API Parolası', required: true, secret: true),
                new Field('storeKey', '3D Store Key', required: true, secret: true, path: 'store.key'),
                new Field('storeType', '3D Modeli (3d, 3d_pay, 3d_host, 3d_pay_hosting)', required: false, default: '3d', path: 'store.type'),
                new Field('allowHalf3D', 'Yarım 3D (mdStatus 2,3,4) Kabulü', required: false, type: 'bool', default: false, path: 'secure.partial'),
            ],
            capabilities: [
                Capability::THREEDS,
                Capability::THREEDPAY,
                Capability::THREEDHOST,
                Capability::NONSECURE,
                Capability::PREAUTH,
                Capability::CAPTURE,
                Capability::CANCEL,
                Capability::REFUND,
                Capability::PARTIAL,
                Capability::QUERY,
                Capability::HOSTED,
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
            throw new Config('3D ödeme için returnUrl zorunludur.');
        }

        $model = $request->hosted ? '3d_pay_hosting' : $this->model;

        if (!$request->hosted && $request->card === null) {
            throw new Config('Kart bilgisi 3D Secure ödeme için zorunludur.');
        }

        $rnd = bin2hex(random_bytes(10));
        $type = $request->capture ? 'Auth' : 'PreAuth';
        $installment = $request->installments > 1 ? (string) $request->installments : '';

        $fields = [
            'clientid' => $this->client,
            'storetype' => $model,
            'amount' => $request->amount->format(),
            'oid' => $request->order,
            'okUrl' => $request->redirect,
            'failUrl' => $request->cancel ?? $request->redirect,
            'rnd' => $rnd,
            'lang' => $request->locale,
            'currency' => $request->amount->currency->numeric(),
            'taksit' => $installment,
            'TranType' => $type,
            'hashAlgorithm' => 'ver3',
        ];

        if ($request->card !== null && !$request->hosted) {
            $fields['pan'] = $request->card->number;
            $fields['Ecom_Payment_Card_ExpDate_Month'] = $request->card->mm();
            $fields['Ecom_Payment_Card_ExpDate_Year'] = $request->card->yy();
            $fields['cv2'] = $request->card->cvv;
        }

        $fields['hash'] = Signer::hashV3($fields, $this->key);

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            context: [
                'model' => $model,
                'installments' => $request->installments,
                'rnd' => $rnd,
            ],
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
        if (!Signer::verifyCallback($callback, $this->key)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'HASH_MISMATCH',
                    detail: 'Nestpay 3D callback hash verification failed.',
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
                    detail: 'Callback orderId, amount, or currency does not match Pending.',
                ),
            );
        }

        $authentication = self::field($callback, 'mdStatus');
        if (!$this->accepted($authentication)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication !== '' ? $authentication : null,
                    detail: self::field($callback, 'mdErrorMsg') ?: '3D authentication failed.',
                ),
                raw: $callback,
            );
        }

        $model = $pending->context['model'] ?? $pending->context['storeType'] ?? null;
        $model = is_string($model) ? $model : $this->model;

        if ($model === '3d_pay' || $model === '3d_pay_hosting') {
            return $this->provision(
                order: $pending->order,
                amount: $pending->amount,
                capture: $pending->capture,
                response: self::field($callback, 'Response'),
                processing: self::field($callback, 'ProcReturnCode'),
                reason: self::field($callback, 'ErrCode') ?: self::field($callback, 'EXTRA_ERRORCODE'),
                message: self::field($callback, 'ErrMsg'),
                transaction: self::field($callback, 'TransId'),
                auth: self::field($callback, 'AuthCode'),
                reference: self::field($callback, 'HostRefNum'),
                raw: $callback,
            );
        }

        $installments = isset($pending->context['installments']) && is_int($pending->context['installments'])
            ? $pending->context['installments']
            : 1;

        $payload = [
            'Name' => $this->username,
            'Password' => $this->password,
            'ClientId' => $this->client,
            'Type' => $pending->capture ? 'Auth' : 'PreAuth',
            'OrderId' => $pending->order,
            'Total' => $pending->amount->format(),
            'Currency' => $pending->amount->currency->numeric(),
            'Taksit' => $installments > 1 ? (string) $installments : '',
            'Number' => self::field($callback, 'md'),
            'PayerTxnId' => self::field($callback, 'xid'),
            'PayerSecurityLevel' => self::field($callback, 'eci'),
            'PayerAuthenticationCode' => self::field($callback, 'cavv'),
            'Mode' => 'P',
        ];

        $ip = self::field($callback, 'clientIp');
        if ($ip !== '') {
            $payload['IPAddress'] = $ip;
        }

        return $this->authorize($payload, $pending->order, $pending->amount, $pending->capture);
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $xml = Xml::build('CC5Request', [
            'Name' => $this->username,
            'Password' => $this->password,
            'ClientId' => $this->client,
            'OrderId' => $orderId,
            'Extra' => [
                'ORDERSTATUS' => 'QUERY',
            ],
        ]);

        $dom = $this->xml($xml, $orderId);
        if ($dom instanceof Result) {
            return $dom;
        }

        $response = trim((string) Xml::text($dom, 'Response'));
        $code = trim((string) Xml::text($dom, 'ProcReturnCode'));
        $state = trim((string) Xml::text($dom, 'TRANS_STAT'));
        $transaction = trim((string) Xml::text($dom, 'TransId'));
        $authorization = trim((string) Xml::text($dom, 'AuthCode'));
        $reference = trim((string) Xml::text($dom, 'HostRefNum'));
        $message = trim((string) Xml::text($dom, 'ErrMsg'));

        if ($response !== 'Approved') {
            return new Result(
                status: $response === '' ? Status::UNKNOWN : Status::FAILED,
                order: $orderId,
                error: Codes::map($code !== '' ? $code : null, $message !== '' ? $message : null),
            );
        }

        $status = match ($state) {
            'S' => Status::PAID,
            'P' => Status::AUTHORIZED,
            'V' => Status::CANCELLED,
            'C' => Status::REFUNDED,
            default => Status::UNKNOWN,
        };

        return new Result(
            status: $status,
            order: $orderId,
            transaction: $transaction !== '' ? $transaction : null,
            auth: $authorization !== '' ? $authorization : null,
            reference: $reference !== '' ? $reference : null,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $payload = [
            'Name' => $this->username,
            'Password' => $this->password,
            'ClientId' => $this->client,
            'Type' => 'Void',
            'OrderId' => $orderId,
        ];

        if ($reference !== null && $reference !== '') {
            $payload['TransId'] = $reference;
        }

        return $this->manage($payload, $orderId, $amount, Status::CANCELLED);
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $payload = [
            'Name' => $this->username,
            'Password' => $this->password,
            'ClientId' => $this->client,
            'Type' => 'Credit',
            'OrderId' => $orderId,
            'Total' => $amount->format(),
            'Currency' => $amount->currency->numeric(),
        ];

        if ($reference !== null && $reference !== '') {
            $payload['TransId'] = $reference;
        }

        return $this->manage($payload, $orderId, $amount, Status::REFUNDED);
    }

    /** Collect all or part of an authorized amount. */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $payload = [
            'Name' => $this->username,
            'Password' => $this->password,
            'ClientId' => $this->client,
            'Type' => 'PostAuth',
            'OrderId' => $orderId,
        ];

        if ($amount !== null) {
            $payload['Total'] = $amount->format();
            $payload['Currency'] = $amount->currency->numeric();
        }

        return $this->manage($payload, $orderId, $amount, Status::PAID);
    }

    /**
     * Submit a payment without a 3D Secure challenge.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    private function direct(Request $request): Result
    {
        if ($request->card === null) {
            throw new Config('Non-3D ödeme için kart bilgisi zorunludur.');
        }

        $payload = [
            'Name' => $this->username,
            'Password' => $this->password,
            'ClientId' => $this->client,
            'Type' => $request->capture ? 'Auth' : 'PreAuth',
            'OrderId' => $request->order,
            'Total' => $request->amount->format(),
            'Currency' => $request->amount->currency->numeric(),
            'Taksit' => $request->installments > 1 ? (string) $request->installments : '',
            'Number' => $request->card->number,
            'Expires' => $request->card->mm() . '/' . $request->card->year,
            'Cvv2Val' => $request->card->cvv,
            'Mode' => 'P',
        ];

        if ($request->ip !== null && $request->ip !== '') {
            $payload['IPAddress'] = $request->ip;
        }

        return $this->authorize($payload, $request->order, $request->amount, $request->capture);
    }

    /**
     * Submit the authorization request.
     *
     * @param array<string, mixed> $payload
     */
    private function authorize(array $payload, string $order, Money $amount, bool $capture): Result
    {
        $xml = Xml::build('CC5Request', $payload);
        $dom = $this->xml($xml, $order, $amount);
        if ($dom instanceof Result) {
            return $dom;
        }

        return $this->provision(
            order: $order,
            amount: $amount,
            capture: $capture,
            response: trim((string) Xml::text($dom, 'Response')),
            processing: trim((string) Xml::text($dom, 'ProcReturnCode')),
            reason: trim((string) Xml::text($dom, 'ERRORCODE')),
            message: trim((string) Xml::text($dom, 'ErrMsg')),
            transaction: trim((string) Xml::text($dom, 'TransId')),
            auth: trim((string) Xml::text($dom, 'AuthCode')),
            reference: trim((string) Xml::text($dom, 'HostRefNum')),
            raw: [],
        );
    }

    /**
     * Submit a follow-up transaction for an existing order.
     *
     * @param array<string, mixed> $payload
     */
    private function manage(
        array $payload,
        string $order,
        ?Money $amount,
        Status $success,
    ): Result {
        $xml = Xml::build('CC5Request', $payload);
        $dom = $this->xml($xml, $order, $amount);
        if ($dom instanceof Result) {
            return $dom;
        }

        $response = trim((string) Xml::text($dom, 'Response'));
        $processing = trim((string) Xml::text($dom, 'ProcReturnCode'));
        $detail = trim((string) Xml::text($dom, 'ERRORCODE'));
        $message = trim((string) Xml::text($dom, 'ErrMsg'));
        $transaction = trim((string) Xml::text($dom, 'TransId'));
        $authorization = trim((string) Xml::text($dom, 'AuthCode'));
        $reference = trim((string) Xml::text($dom, 'HostRefNum'));

        if ($response === 'Approved' && $processing === '00') {
            return new Result(
                status: $success,
                order: $order,
                amount: $amount,
                transaction: $transaction !== '' ? $transaction : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $reference !== '' ? $reference : null,
            );
        }

        if ($response === 'Declined' || $response === 'Decline' || $response === 'Error') {
            $code = $processing !== '' && $processing !== '99' ? $processing : ($detail !== '' ? $detail : $processing);

            return new Result(
                status: Status::DECLINED,
                order: $order,
                amount: $amount,
                error: Codes::map($code !== '' ? $code : null, $message !== '' ? $message : null),
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $order,
            amount: $amount,
            error: new Error(
                code: Code::UNAVAILABLE,
                remote: $processing !== '' ? $processing : null,
                detail: $message !== '' ? $message : 'Tanınmayan Nestpay yanıtı.',
            ),
        );
    }

    /** Submit an XML request and parse the response. */
    private function xml(string $xml, string $order, ?Money $amount = null): \DOMDocument|Result
    {
        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
                body: 'DATA=' . rawurlencode($xml),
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

        $dom = Xml::parse($response->body);
        if ($dom === null) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(
                    code: Code::UNAVAILABLE,
                    remote: (string) $response->status,
                    detail: 'Nestpay XML yanıtı ayrıştırılamadı.',
                ),
            );
        }

        return $dom;
    }

    /**
     * Map the authorization response to a payment result.
     *
     * @param array<string, mixed> $raw
     */
    private function provision(
        string $order,
        Money $amount,
        bool $capture,
        string $response,
        string $processing,
        string $reason,
        string $message,
        string $transaction,
        string $auth,
        string $reference,
        array $raw,
    ): Result {
        if ($response === 'Approved' && $processing === '00') {
            return new Result(
                status: $capture ? Status::PAID : Status::AUTHORIZED,
                order: $order,
                amount: $amount,
                transaction: $transaction !== '' ? $transaction : null,
                auth: $auth !== '' ? $auth : null,
                reference: $reference !== '' ? $reference : null,
                raw: $raw,
            );
        }

        if ($response === 'Declined' || $response === 'Decline' || $response === 'Error') {
            $code = $processing !== '' && $processing !== '99'
                ? $processing
                : ($reason !== '' ? $reason : $processing);

            $error = Codes::map($code !== '' ? $code : null, $message !== '' ? $message : null);

            return new Result(
                status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                order: $order,
                amount: $amount,
                error: $error,
                raw: $raw,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $order,
            amount: $amount,
            error: new Error(
                code: Code::UNAVAILABLE,
                remote: $processing !== '' ? $processing : null,
                detail: $message !== '' ? $message : 'Tanınmayan Nestpay provizyon yanıtı.',
            ),
            raw: $raw,
        );
    }

    /**
     * Compare callback details with the pending payment.
     *
     * @param array<string, mixed> $callback
     */
    private function matches(Pending $pending, array $callback): bool
    {
        $order = self::field($callback, 'oid');
        $received = self::field($callback, 'amount');
        $currency = self::field($callback, 'currency');

        if ($order !== $pending->order) {
            return false;
        }

        if ($currency !== $pending->amount->currency->numeric()) {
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
     * Read a scalar callback field.
     *
     * @param array<string, mixed> $callback
     */
    private static function field(array $callback, string $key): string
    {
        if (isset($callback[$key]) && is_scalar($callback[$key])) {
            return trim((string) $callback[$key]);
        }

        $lower = strtolower($key);
        foreach ($callback as $k => $v) {
            if (strtolower($k) === $lower && is_scalar($v)) {
                return trim((string) $v);
            }
        }

        return '';
    }
}
