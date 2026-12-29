<?php

declare(strict_types=1);

namespace Vpos\Driver\PayFor;

use DOMDocument;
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
 * Processes payments through PayFor.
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
    private readonly string $member;
    private readonly string $merchant;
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
        $this->merchant = $settings->string('merchant.id');
        $this->user = $settings->string('user.code');
        $this->password = $settings->string('user.password');
        $this->key = $settings->string('store.key');

        $default = $definition['options']['member'] ?? $definition['options']['mbrId'] ?? null;
        $this->member = $settings->string('member.id', is_string($default) ? $default : '5');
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
            driver: 'payfor',
            fields: [
                new Field('merchantId', 'Üye İşyeri No (MerchantId)', required: true, path: 'merchant.id'),
                new Field('userCode', 'Kullanıcı Kodu (UserCode)', required: true, path: 'user.code'),
                new Field('userPass', 'Kullanıcı Parolası (UserPass)', required: true, secret: true, path: 'user.password'),
                new Field('merchantPass', '3D Mağaza Anahtarı (MerchantPass)', required: true, secret: true, path: 'store.key'),
                new Field('mbrId', 'Kurum Kodu (MbrId)', required: false, default: '5', path: 'member.id'),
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
            throw new Config('PayFor 3D ödeme için returnUrl zorunludur.');
        }

        $model = $request->hosted ? '3DHost' : $this->model;
        if (!$request->hosted && $request->card === null) {
            throw new Config('PayFor 3D ödeme için kart bilgisi zorunludur.');
        }

        $type = $request->capture ? 'Auth' : 'PreAuth';
        $decimal = $request->amount->format();
        $installment = $request->installments > 1 ? (string) $request->installments : '0';
        $failure = $request->cancel ?? $request->redirect;
        $rnd = bin2hex(random_bytes(10));

        $fields = [
            'MbrId' => $this->member,
            'MerchantID' => $this->merchant,
            'UserCode' => $this->user,
            'OrderId' => $request->order,
            'Lang' => strtoupper($request->locale) === 'EN' ? 'EN' : 'TR',
            'SecureType' => $model,
            'TxnType' => $type,
            'PurchAmount' => $decimal,
            'InstallmentCount' => $installment,
            'Currency' => $request->amount->currency->numeric(),
            'OkUrl' => $request->redirect,
            'FailUrl' => $failure,
            'Rnd' => $rnd,
        ];

        if ($request->card !== null && !$request->hosted) {
            $fields['CardHolderName'] = $request->card->holder;
            $fields['Pan'] = $request->card->number;
            $fields['Expiry'] = $request->card->mm() . $request->card->yy();
            $fields['Cvv2'] = $request->card->cvv;
        }

        $fields['Hash'] = Signer::hash3D(
            mbrId: $this->member,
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
        if (!Signer::verifyCallback($callback, $this->merchant, $this->key, $this->user)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'HASH_MISMATCH',
                    detail: 'PayFor 3D callback ResponseHash verification failed.',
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
                    detail: 'Callback OrderId, PurchAmount, or Currency does not match Pending.',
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
                    detail: self::text($callback, 'ErrMsg') ?: 'PayFor 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $model = $pending->context['model'] ?? $pending->context['secureType'] ?? null;
        $model = is_string($model) ? $model : $this->model;

        if ($model === '3DPay' || $model === '3DHost') {
            $code = self::text($callback, 'ProcReturnCode');
            if ($code === '00') {
                return new Result(
                    status: $pending->capture ? Status::PAID : Status::AUTHORIZED,
                    order: $pending->order,
                    amount: $pending->amount,
                    transaction: self::text($callback, 'HostRefNum') ?: null,
                    auth: self::text($callback, 'AuthCode') ?: null,
                    reference: self::text($callback, 'HostRefNum') ?: null,
                    raw: $callback,
                );
            }

            return new Result(
                status: Status::DECLINED,
                order: $pending->order,
                amount: $pending->amount,
                error: Codes::map($code !== '' ? $code : null, self::text($callback, 'ErrMsg') ?: null),
                raw: $callback,
            );
        }

        $payload = [
            'RequestGuid' => self::text($callback, 'RequestGuid'),
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'OrderId' => $pending->order,
            'SecureType' => '3DModelPayment',
        ];

        $dom = $this->xml($payload, $pending->order, $pending->amount);
        if ($dom instanceof Result) {
            return $dom;
        }

        return $this->response(
            $dom,
            $pending->order,
            $pending->amount,
            $pending->capture ? Status::PAID : Status::AUTHORIZED,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $dom = $this->xml([
            'MbrId' => $this->member,
            'MerchantId' => $this->merchant,
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'OrgOrderId' => $orderId,
            'SecureType' => 'Inquiry',
            'TxnType' => 'OrderInquiry',
            'Lang' => 'TR',
        ], $orderId);

        if ($dom instanceof Result) {
            return $dom;
        }

        $code = trim((string) Xml::text($dom, 'ProcReturnCode'));
        if ($code !== '00') {
            return $this->response($dom, $orderId, null, Status::PAID);
        }

        $state = strtoupper(trim((string) Xml::text($dom, 'TxnStatus')));
        $status = match ($state) {
            'N', 'S', 'APPROVED' => Status::PAID,
            'V', 'VOID' => Status::CANCELLED,
            'R', 'REFUND' => Status::REFUNDED,
            default => Status::UNKNOWN,
        };

        $reference = trim((string) Xml::text($dom, 'HostRefNum'));
        $authorization = trim((string) Xml::text($dom, 'AuthCode'));

        return new Result(
            status: $status,
            order: $orderId,
            transaction: $reference !== '' ? $reference : null,
            auth: $authorization !== '' ? $authorization : null,
            reference: $reference !== '' ? $reference : null,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $dom = $this->xml([
            'MbrId' => $this->member,
            'MerchantId' => $this->merchant,
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'OrgOrderId' => $orderId,
            'SecureType' => 'NonSecure',
            'TxnType' => 'Void',
            'Currency' => ($amount !== null ? $amount->currency : Currency::TRY)->numeric(),
            'Lang' => 'TR',
        ], $orderId, $amount);

        if ($dom instanceof Result) {
            return $dom;
        }

        return $this->response($dom, $orderId, $amount, Status::CANCELLED);
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $dom = $this->xml([
            'MbrId' => $this->member,
            'MerchantId' => $this->merchant,
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'OrgOrderId' => $orderId,
            'SecureType' => 'NonSecure',
            'TxnType' => 'Refund',
            'PurchAmount' => $amount->format(),
            'Currency' => $amount->currency->numeric(),
            'Lang' => 'TR',
        ], $orderId, $amount);

        if ($dom instanceof Result) {
            return $dom;
        }

        return $this->response($dom, $orderId, $amount, Status::REFUNDED);
    }

    /**
     * Collect all or part of an authorized amount.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($amount === null) {
            throw new Config('PayFor kapama (PostAuth) işlemi için tutar zorunludur.');
        }

        $dom = $this->xml([
            'MbrId' => $this->member,
            'MerchantId' => $this->merchant,
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'OrgOrderId' => $orderId,
            'SecureType' => 'NonSecure',
            'TxnType' => 'PostAuth',
            'PurchAmount' => $amount->format(),
            'Currency' => $amount->currency->numeric(),
            'Lang' => 'TR',
        ], $orderId, $amount);

        if ($dom instanceof Result) {
            return $dom;
        }

        return $this->response($dom, $orderId, $amount, Status::PAID);
    }

    /**
     * Submit a payment without a 3D Secure challenge.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    private function direct(Request $request): Result
    {
        if ($request->card === null) {
            throw new Config('PayFor Non-3D ödeme için kart bilgisi zorunludur.');
        }

        $dom = $this->xml([
            'MbrId' => $this->member,
            'MerchantId' => $this->merchant,
            'UserCode' => $this->user,
            'UserPass' => $this->password,
            'MOTO' => '0',
            'OrderId' => $request->order,
            'SecureType' => 'NonSecure',
            'TxnType' => $request->capture ? 'Auth' : 'PreAuth',
            'PurchAmount' => $request->amount->format(),
            'Currency' => $request->amount->currency->numeric(),
            'InstallmentCount' => $request->installments > 1 ? (string) $request->installments : '0',
            'Lang' => strtoupper($request->locale) === 'EN' ? 'EN' : 'TR',
            'CardHolderName' => $request->card->holder,
            'Pan' => $request->card->number,
            'Expiry' => $request->card->mm() . $request->card->yy(),
            'Cvv2' => $request->card->cvv,
        ], $request->order, $request->amount);

        if ($dom instanceof Result) {
            return $dom;
        }

        return $this->response(
            $dom,
            $request->order,
            $request->amount,
            $request->capture ? Status::PAID : Status::AUTHORIZED,
        );
    }

    /** Convert the provider response into a payment result. */
    private function response(
        DOMDocument $dom,
        string $order,
        ?Money $amount,
        Status $success,
    ): Result {
        $code = trim((string) Xml::text($dom, 'ProcReturnCode'));
        $message = trim((string) Xml::text($dom, 'ErrMsg'));
        $reference = trim((string) Xml::text($dom, 'HostRefNum'));
        $authorization = trim((string) Xml::text($dom, 'AuthCode'));

        if ($code === '00') {
            return new Result(
                status: $success,
                order: $order,
                amount: $amount,
                transaction: $reference !== '' ? $reference : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $reference !== '' ? $reference : null,
            );
        }

        if ($code !== '') {
            $error = Codes::map($code, $message !== '' ? $message : null);

            return new Result(
                status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                order: $order,
                amount: $amount,
                error: $error,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $order,
            amount: $amount,
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan PayFor yanıtı.'),
        );
    }

    /**
     * Submit an XML request and parse the response.
     *
     * @param array<string, mixed> $payload
     */
    private function xml(array $payload, string $order, ?Money $amount = null): DOMDocument|Result
    {
        $xml = Xml::build('PayforRequest', $payload);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api,
                headers: ['Content-Type' => 'text/xml; charset=UTF-8'],
                body: $xml,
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

        $dom = Xml::parse($response->body);
        if ($dom === null) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(
                    code: Code::UNAVAILABLE,
                    remote: (string) $response->status,
                    detail: 'PayFor XML yanıtı ayrıştırılamadı.',
                ),
            );
        }

        return $dom;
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
