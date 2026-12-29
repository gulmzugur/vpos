<?php

declare(strict_types=1);

namespace Vpos\Driver\InterPos;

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

/**
 * Processes payments through InterPOS.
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
    private readonly string $shop;
    private readonly string $user;
    private readonly string $password;
    private readonly string $key;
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
        $this->shop = $settings->string('shop.code');
        $this->user = $settings->string('user.code');
        $this->password = $settings->string('user.password');
        $this->key = $settings->string('store.key');
        $model = $settings->value('secure.type');
        $this->model = is_string($model) && $model !== ''
            ? $model
            : '3DModel';
        $this->partial = $settings->enabled('secure.partial');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = $endpoints->require('api');
        $this->secure = $endpoints->require('3d');
        $this->hosted = $endpoints->optional('hosted') ?? $this->secure;
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'interpos',
            fields: [
                new Field('shopCode', 'Mağaza Kodu (ShopCode)', required: true, path: 'shop.code'),
                new Field('userCode', 'Kullanıcı Kodu (UserCode)', required: true, path: 'user.code'),
                new Field('userPass', 'Kullanıcı Parolası (UserPass)', required: true, secret: true, path: 'user.password'),
                new Field('merchantPass', '3D Anahtarı (MerchantPass)', required: true, secret: true, path: 'store.key'),
                new Field('secureType', '3D Modeli (3DModel, 3DPay, 3DHost)', required: false, default: '3DModel', path: 'secure.type'),
                new Field('allowHalf3D', 'Yarım 3D (3DStatus 2,3,4) Kabulü', required: false, type: 'bool', default: false, path: 'secure.partial'),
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
            throw new Config('InterPOS 3D ödeme için returnUrl zorunludur.');
        }

        $model = $request->hosted ? '3DHost' : $this->model;
        if (!$request->hosted && $request->card === null) {
            throw new Config('InterPOS 3D ödeme için kart bilgisi zorunludur.');
        }

        $type = $request->capture ? 'Auth' : 'PreAuth';
        $decimal = $request->amount->format();
        $installment = $request->installments > 1 ? (string) $request->installments : '';
        $failure = $request->cancel ?? $request->redirect;
        $rnd = bin2hex(random_bytes(10));

        $fields = [
            'ShopCode' => $this->shop,
            'TxnType' => $type,
            'SecureType' => $model,
            'PurchAmount' => $decimal,
            'OrderId' => $request->order,
            'OkUrl' => $request->redirect,
            'FailUrl' => $failure,
            'Rnd' => $rnd,
            'Lang' => strtolower($request->locale) === 'en' ? 'en' : 'tr',
            'Currency' => $request->amount->currency->numeric(),
            'InstallmentCount' => $installment,
        ];

        if ($request->card !== null && !$request->hosted) {
            $fields['Pan'] = $request->card->number;
            $fields['Expiry'] = $request->card->mm() . $request->card->yy();
            $fields['Cvv2'] = $request->card->cvv;
        }

        $fields['Hash'] = Signer::hash3D(
            shopCode: $this->shop,
            order: $request->order,
            amount: $decimal,
            okUrl: $request->redirect,
            failUrl: $failure,
            txnType: $type,
            installmentCount: $installment,
            rnd: $rnd,
            merchantPass: $this->key,
        );

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            context: [
                'model' => $model,
                'installments' => $request->installments,
            ],
        );

        return new Result(
            status: Status::ACTION,
            order: $request->order,
            amount: $request->amount,
            pending: $pending,
            action: Action::post($request->hosted ? $this->hosted : $this->secure, $fields),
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
                    detail: 'InterPOS 3D callback HASH doğrulaması başarısız.',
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
                    detail: 'Callback OrderId, PurchAmount veya Currency uyuşmuyor.',
                ),
            );
        }

        $authentication = self::text($callback, '3DStatus');
        if (!$this->accepted($authentication)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication !== '' ? $authentication : null,
                    detail: self::text($callback, 'ErrorMessage') ?: 'InterPOS 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $model = $pending->context['model'] ?? $pending->context['secureType'] ?? null;
        $model = is_string($model) ? $model : $this->model;

        if ($model === '3DPay' || $model === '3DHost') {
            return $this->response(
                $callback,
                $pending->order,
                $pending->amount,
                $pending->capture ? Status::PAID : Status::AUTHORIZED,
            );
        }

        $installments = isset($pending->context['installments']) && is_int($pending->context['installments'])
            ? $pending->context['installments']
            : 1;

        return $this->form([
            'ShopCode' => $this->shop,
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'TxnType' => $pending->capture ? 'Auth' : 'PreAuth',
            'SecureType' => 'NonSecure',
            'OrderId' => $pending->order,
            'PurchAmount' => $pending->amount->format(),
            'Currency' => $pending->amount->currency->numeric(),
            'InstallmentCount' => $installments > 1 ? (string) $installments : '',
            'MD' => self::text($callback, 'MD'),
            'PayerTxnId' => self::text($callback, 'PayerTxnId'),
            'Eci' => self::text($callback, 'Eci'),
            'PayerAuthenticationCode' => self::text($callback, 'PayerAuthenticationCode'),
            'MOTO' => '0',
            'Lang' => 'tr',
        ], $pending->order, $pending->amount, $pending->capture ? Status::PAID : Status::AUTHORIZED);
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        return $this->form([
            'ShopCode' => $this->shop,
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'orgOrderId' => $orderId,
            'TxnType' => 'StatusHistory',
            'SecureType' => 'NonSecure',
            'Lang' => 'tr',
        ], $orderId, null, Status::PAID);
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        return $this->form([
            'ShopCode' => $this->shop,
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'orgOrderId' => $orderId,
            'TxnType' => 'Void',
            'SecureType' => 'NonSecure',
            'Lang' => 'tr',
        ], $orderId, $amount, Status::CANCELLED);
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        return $this->form([
            'ShopCode' => $this->shop,
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'orgOrderId' => $orderId,
            'PurchAmount' => $amount->format(),
            'TxnType' => 'Refund',
            'SecureType' => 'NonSecure',
            'MOTO' => '0',
            'Lang' => 'tr',
        ], $orderId, $amount, Status::REFUNDED);
    }

    /**
     * Collect all or part of an authorized amount.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($amount === null) {
            throw new Config('InterPOS kapama (PostAuth) için tutar zorunludur.');
        }

        return $this->form([
            'ShopCode' => $this->shop,
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'orgOrderId' => $orderId,
            'PurchAmount' => $amount->format(),
            'Currency' => $amount->currency->numeric(),
            'TxnType' => 'PostAuth',
            'SecureType' => 'NonSecure',
            'MOTO' => '0',
        ], $orderId, $amount, Status::PAID);
    }

    /**
     * Submit a payment without a 3D Secure challenge.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    private function direct(Request $request): Result
    {
        if ($request->card === null) {
            throw new Config('InterPOS Non-3D ödeme için kart bilgisi zorunludur.');
        }

        return $this->form([
            'ShopCode' => $this->shop,
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'TxnType' => $request->capture ? 'Auth' : 'PreAuth',
            'SecureType' => 'NonSecure',
            'OrderId' => $request->order,
            'PurchAmount' => $request->amount->format(),
            'Currency' => $request->amount->currency->numeric(),
            'InstallmentCount' => $request->installments > 1 ? (string) $request->installments : '',
            'MOTO' => '0',
            'Lang' => strtolower($request->locale) === 'en' ? 'en' : 'tr',
            'Pan' => $request->card->number,
            'Expiry' => $request->card->mm() . $request->card->yy(),
            'Cvv2' => $request->card->cvv,
        ], $request->order, $request->amount, $request->capture ? Status::PAID : Status::AUTHORIZED);
    }

    /**
     * Submit form fields and parse the provider response.
     *
     * @param array<string, string> $params
     */
    private function form(
        array $params,
        string $order,
        ?Money $amount,
        Status $success,
    ): Result {
        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api,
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

        $parsed = self::parse($response->body);

        return $this->response($parsed, $order, $amount, $success);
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
    ): Result {
        $code = self::text($data, 'ProcReturnCode');
        $message = self::text($data, 'ErrorMessage') ?: self::text($data, 'ErrMsg');
        $reference = self::text($data, 'HostRefNum');
        $authorization = self::text($data, 'AuthCode');
        $transaction = self::text($data, 'TransId') ?: $reference;

        if ($code === '00') {
            return new Result(
                status: $success,
                order: $order,
                amount: $amount,
                transaction: $transaction !== '' ? $transaction : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $reference !== '' ? $reference : null,
                raw: $data,
            );
        }

        if ($code !== '') {
            $error = Codes::map($code, $message !== '' ? $message : null);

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
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan InterPOS yanıtı.'),
            raw: $data,
        );
    }

    /**
     * Parse the provider's delimited response.
     *
     * @return array<string, string>
     */
    private static function parse(string $body): array
    {
        $result = [];
        foreach (explode(';;', $body) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) === 2) {
                $key = trim($parts[0]);
                if ($key !== '') {
                    $result[$key] = trim($parts[1]);
                }
            }
        }

        return $result;
    }

    /**
     * Compare callback details with the pending payment.
     *
     * @param array<string, mixed> $callback
     */
    private function matches(Pending $pending, array $callback): bool
    {
        $order = self::text($callback, 'OrderId');
        $received = self::text($callback, 'PurchAmount');
        $currency = self::text($callback, 'Currency');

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
    private function accepted(string $status): bool
    {
        if ($status === '1') {
            return true;
        }

        return $this->partial && in_array($status, ['2', '3', '4'], true);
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
