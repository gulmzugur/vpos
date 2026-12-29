<?php

declare(strict_types=1);

namespace Vpos\Driver\Garanti;

use DOMDocument;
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
 * Processes payments through Garanti BBVA GVPS.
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
    private const string VERSION = '512';

    private readonly string $merchant;
    private readonly string $terminal;
    private readonly string $username;
    private readonly string $password;
    private readonly string $operator;
    private readonly string $refund;
    private readonly string $key;
    private readonly string $model;
    private readonly bool $partial;
    private readonly string $mode;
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
        $this->merchant = $settings->string('merchant.id');
        $this->terminal = $settings->string('terminal.id');
        $this->password = $settings->string('password');
        $this->key = $settings->string('store.key');

        $this->username = $settings->string('username', 'PROVAUT');
        $this->operator = $settings->string('refund.username', 'PROVRFN');
        $this->refund = $settings->string('refund.password', $this->password);
        $this->model = $settings->string('store.type', '3D');
        $this->partial = $settings->enabled('secure.partial');
        $this->mode = $sandbox ? 'TEST' : 'PROD';

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = $endpoints->require('api');
        $this->secure = $endpoints->require('3d');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'garanti',
            fields: [
                new Field('merchantId', 'Üye İşyeri No (MerchantID)', required: true, path: 'merchant.id'),
                new Field('terminalId', 'Terminal ID', required: true, path: 'terminal.id'),
                new Field('password', 'Provizyon Parolası (PROVAUT)', required: true, secret: true),
                new Field('storeKey', '3D Güvenlik Anahtarı (Store Key)', required: true, secret: true, path: 'store.key'),
                new Field('username', 'Provizyon Kullanıcı Adı', required: false, default: 'PROVAUT'),
                new Field('refundUsername', 'İptal/İade Kullanıcı Adı', required: false, default: 'PROVRFN', path: 'refund.username'),
                new Field('refundPassword', 'İptal/İade Parolası', required: false, secret: true, path: 'refund.password'),
                new Field('storeType', '3D Güvenlik Seviyesi (3D veya 3D_PAY)', required: false, default: '3D', path: 'store.type'),
                new Field('allowHalf3D', 'Yarım 3D (mdstatus 2,3,4) Kabulü', required: false, type: 'bool', default: false, path: 'secure.partial'),
            ],
            capabilities: [
                Capability::THREEDS,
                Capability::THREEDPAY,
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
        if (!$request->secure) {
            return $this->direct($request);
        }

        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('Garanti 3D ödeme için returnUrl zorunludur.');
        }

        if ($request->card === null) {
            throw new Config('Garanti 3D ödeme için kart bilgisi zorunludur.');
        }

        $type = $request->capture ? 'sales' : 'preauth';
        $minor = (string) $request->amount->amount;
        $currency = $request->amount->currency->numeric();
        $installment = $request->installments > 1 ? (string) $request->installments : '';
        $failure = $request->cancel ?? $request->redirect;
        $ip = $request->ip ?? '127.0.0.1';

        $hash = Signer::hash3D(
            terminalId: $this->terminal,
            order: $request->order,
            amount: $minor,
            currencyCode: $currency,
            successUrl: $request->redirect,
            errorUrl: $failure,
            txType: $type,
            installmentCount: $installment,
            storeKey: $this->key,
            password: $this->password,
        );

        $fields = [
            'secure3dsecuritylevel' => $this->model,
            'mode' => $this->mode,
            'apiversion' => self::VERSION,
            'terminalprovuserid' => $this->username,
            'terminaluserid' => $this->username,
            'terminalmerchantid' => $this->merchant,
            'terminalid' => $this->terminal,
            'txntype' => $type,
            'txnamount' => $minor,
            'txncurrencycode' => $currency,
            'txninstallmentcount' => $installment,
            'orderid' => $request->order,
            'successurl' => $request->redirect,
            'errorurl' => $failure,
            'customeripaddress' => $ip,
            'customeremailaddress' => $request->email ?? '',
            'cardnumber' => $request->card->number,
            'cardexpiredatemonth' => $request->card->mm(),
            'cardexpiredateyear' => $request->card->yy(),
            'cardcvv2' => $request->card->cvv,
            'secure3dhash' => $hash,
        ];

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            context: [
                'model' => $this->model,
                'installments' => $request->installments,
                'type' => $type,
                'ip' => $ip,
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
                    detail: 'Garanti 3D callback hash verification failed.',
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
                    detail: 'Callback orderid, txnamount, or txncurrencycode does not match Pending.',
                ),
            );
        }

        $authentication = self::field($callback, 'mdstatus');
        if (!$this->accepted($authentication)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication !== '' ? $authentication : null,
                    detail: self::field($callback, 'mderrormessage') ?: '3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $model = $pending->context['model'] ?? $pending->context['storeType'] ?? null;
        $model = is_string($model) ? $model : $this->model;

        if (strtoupper($model) === '3D_PAY') {
            $code = self::field($callback, 'procreturncode');
            $message = self::field($callback, 'errmsg') ?: self::field($callback, 'hostmsg');
            if ($code === '00') {
                return new Result(
                    status: $pending->capture ? Status::PAID : Status::AUTHORIZED,
                    order: $pending->order,
                    amount: $pending->amount,
                    transaction: self::field($callback, 'hostrefnum') ?: null,
                    auth: self::field($callback, 'authcode') ?: null,
                    reference: self::field($callback, 'hostrefnum') ?: null,
                    raw: $callback,
                );
            }

            return new Result(
                status: Status::DECLINED,
                order: $pending->order,
                amount: $pending->amount,
                error: Codes::map($code !== '' ? $code : null, $message !== '' ? $message : null),
                raw: $callback,
            );
        }

        $type = $pending->capture ? 'sales' : 'preauth';
        $minor = (string) $pending->amount->amount;
        $currency = $pending->amount->currency->numeric();
        $installments = isset($pending->context['installments']) && is_int($pending->context['installments'])
            ? $pending->context['installments']
            : 1;
        $ip = self::field($callback, 'customeripaddress')
            ?: (isset($pending->context['ip']) && is_string($pending->context['ip']) ? $pending->context['ip'] : '127.0.0.1');

        $input = Signer::hashApi(
            order: $pending->order,
            terminalId: $this->terminal,
            cardNumber: '',
            amount: $minor,
            currencyCode: $currency,
            password: $this->password,
        );

        $payload = [
            'Mode' => $this->mode,
            'Version' => self::VERSION,
            'Terminal' => [
                'ProvUserID' => $this->username,
                'HashData' => $input,
                'UserID' => $this->username,
                'ID' => $this->terminal,
                'MerchantID' => $this->merchant,
            ],
            'Customer' => [
                'IPAddress' => $ip,
            ],
            'Order' => [
                'OrderID' => $pending->order,
            ],
            'Transaction' => [
                'Type' => $type,
                'InstallmentCnt' => $installments > 1 ? (string) $installments : '',
                'Amount' => $minor,
                'CurrencyCode' => $currency,
                'CardholderPresentCode' => '13',
                'MotoInd' => 'N',
                'Secure3D' => [
                    'AuthenticationCode' => self::field($callback, 'cavv'),
                    'SecurityLevel' => self::field($callback, 'eci'),
                    'TxnID' => self::field($callback, 'xid'),
                    'Md' => self::field($callback, 'md'),
                ],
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
        $decimal = '100'; // Garanti orderinq sabit tutar (1.00 TRY)
        $currency = Currency::TRY->numeric();

        $input = Signer::hashApi(
            order: $orderId,
            terminalId: $this->terminal,
            cardNumber: '',
            amount: $decimal,
            currencyCode: $currency,
            password: $this->password,
        );

        $payload = [
            'Mode' => $this->mode,
            'Version' => self::VERSION,
            'Terminal' => [
                'ProvUserID' => $this->username,
                'HashData' => $input,
                'UserID' => $this->username,
                'ID' => $this->terminal,
                'MerchantID' => $this->merchant,
            ],
            'Customer' => [
                'IPAddress' => '127.0.0.1',
            ],
            'Order' => [
                'OrderID' => $orderId,
            ],
            'Transaction' => [
                'Type' => 'orderinq',
                'InstallmentCnt' => '',
                'Amount' => $decimal,
                'CurrencyCode' => $currency,
                'CardholderPresentCode' => '0',
                'MotoInd' => 'N',
            ],
        ];

        $dom = $this->xml($payload, $orderId);
        if ($dom instanceof Result) {
            return $dom;
        }

        $code = trim((string) Xml::text($dom, 'Code'));
        $reason = trim((string) Xml::text($dom, 'ReasonCode'));
        $message = trim((string) Xml::text($dom, 'ErrorMsg'));
        $state = strtoupper(trim((string) Xml::text($dom, 'Status')));
        $reference = trim((string) Xml::text($dom, 'RetrefNum'));
        $authorization = trim((string) Xml::text($dom, 'AuthCode'));

        if ($code !== '00') {
            return new Result(
                status: $code === '' ? Status::UNKNOWN : Status::FAILED,
                order: $orderId,
                error: Codes::map($reason !== '' ? $reason : $code, $message !== '' ? $message : null),
            );
        }

        $status = match ($state) {
            'APPROVED', 'SETTLED' => Status::PAID,
            'PREAUTH' => Status::AUTHORIZED,
            'VOIDED', 'CANCELLED' => Status::CANCELLED,
            'REFUNDED' => Status::REFUNDED,
            default => Status::UNKNOWN,
        };

        return new Result(
            status: $status,
            order: $orderId,
            transaction: $reference !== '' ? $reference : null,
            auth: $authorization !== '' ? $authorization : null,
            reference: $reference !== '' ? $reference : null,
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
            throw new Config('Garanti iptal (void) işlemi için OriginalRetrefNum (reference) zorunludur.');
        }

        $decimal = $amount !== null ? (string) $amount->amount : '100';
        $currency = $amount !== null ? $amount->currency->numeric() : Currency::TRY->numeric();

        $input = Signer::hashApi(
            order: $orderId,
            terminalId: $this->terminal,
            cardNumber: '',
            amount: $decimal,
            currencyCode: $currency,
            password: $this->refund,
        );

        $payload = [
            'Mode' => $this->mode,
            'Version' => self::VERSION,
            'Terminal' => [
                'ProvUserID' => $this->operator,
                'HashData' => $input,
                'UserID' => $this->operator,
                'ID' => $this->terminal,
                'MerchantID' => $this->merchant,
            ],
            'Customer' => ['IPAddress' => '127.0.0.1'],
            'Order' => ['OrderID' => $orderId],
            'Transaction' => [
                'Type' => 'void',
                'InstallmentCnt' => '',
                'Amount' => $decimal,
                'CurrencyCode' => $currency,
                'CardholderPresentCode' => '0',
                'MotoInd' => 'N',
                'OriginalRetrefNum' => $reference,
            ],
        ];

        return $this->send($payload, $orderId, $amount, Status::CANCELLED);
    }

    /**
     * Return the requested amount to the payer.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        if ($reference === null || trim($reference) === '') {
            throw new Config('Garanti iade (refund) işlemi için OriginalRetrefNum (reference) zorunludur.');
        }

        $minor = (string) $amount->amount;
        $currency = $amount->currency->numeric();

        $input = Signer::hashApi(
            order: $orderId,
            terminalId: $this->terminal,
            cardNumber: '',
            amount: $minor,
            currencyCode: $currency,
            password: $this->refund,
        );

        $payload = [
            'Mode' => $this->mode,
            'Version' => self::VERSION,
            'Terminal' => [
                'ProvUserID' => $this->operator,
                'HashData' => $input,
                'UserID' => $this->operator,
                'ID' => $this->terminal,
                'MerchantID' => $this->merchant,
            ],
            'Customer' => ['IPAddress' => '127.0.0.1'],
            'Order' => ['OrderID' => $orderId],
            'Transaction' => [
                'Type' => 'refund',
                'InstallmentCnt' => '',
                'Amount' => $minor,
                'CurrencyCode' => $currency,
                'CardholderPresentCode' => '0',
                'MotoInd' => 'N',
                'OriginalRetrefNum' => $reference,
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
        if ($reference === null || trim($reference) === '') {
            throw new Config('Garanti kapama (postauth) işlemi için OriginalRetrefNum (reference) zorunludur.');
        }

        if ($amount === null) {
            throw new Config('Garanti kapama (postauth) işlemi için tutar zorunludur.');
        }

        $minor = (string) $amount->amount;
        $currency = $amount->currency->numeric();

        $input = Signer::hashApi(
            order: $orderId,
            terminalId: $this->terminal,
            cardNumber: '',
            amount: $minor,
            currencyCode: $currency,
            password: $this->password,
        );

        $payload = [
            'Mode' => $this->mode,
            'Version' => self::VERSION,
            'Terminal' => [
                'ProvUserID' => $this->username,
                'HashData' => $input,
                'UserID' => $this->username,
                'ID' => $this->terminal,
                'MerchantID' => $this->merchant,
            ],
            'Customer' => ['IPAddress' => '127.0.0.1'],
            'Order' => ['OrderID' => $orderId],
            'Transaction' => [
                'Type' => 'postauth',
                'Amount' => $minor,
                'CurrencyCode' => $currency,
                'OriginalRetrefNum' => $reference,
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
            throw new Config('Garanti Non-3D ödeme için kart bilgisi zorunludur.');
        }

        $type = $request->capture ? 'sales' : 'preauth';
        $minor = (string) $request->amount->amount;
        $currency = $request->amount->currency->numeric();

        $input = Signer::hashApi(
            order: $request->order,
            terminalId: $this->terminal,
            cardNumber: $request->card->number,
            amount: $minor,
            currencyCode: $currency,
            password: $this->password,
        );

        $payload = [
            'Mode' => $this->mode,
            'Version' => self::VERSION,
            'Terminal' => [
                'ProvUserID' => $this->username,
                'HashData' => $input,
                'UserID' => $this->username,
                'ID' => $this->terminal,
                'MerchantID' => $this->merchant,
            ],
            'Customer' => [
                'IPAddress' => $request->ip ?? '127.0.0.1',
                'EmailAddress' => $request->email ?? '',
            ],
            'Card' => [
                'Number' => $request->card->number,
                'ExpireDate' => $request->card->mm() . $request->card->yy(),
                'CVV2' => $request->card->cvv,
            ],
            'Order' => [
                'OrderID' => $request->order,
            ],
            'Transaction' => [
                'Type' => $type,
                'InstallmentCnt' => $request->installments > 1 ? (string) $request->installments : '',
                'Amount' => $minor,
                'CurrencyCode' => $currency,
                'CardholderPresentCode' => '0',
                'MotoInd' => 'N',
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
        $dom = $this->xml($payload, $order, $amount);
        if ($dom instanceof Result) {
            return $dom;
        }

        $code = trim((string) Xml::text($dom, 'Code'));
        $reason = trim((string) Xml::text($dom, 'ReasonCode'));
        $message = trim((string) Xml::text($dom, 'Message'));
        $detail = trim((string) Xml::text($dom, 'ErrorMsg'));
        $system = trim((string) Xml::text($dom, 'SysErrMsg'));
        $reference = trim((string) Xml::text($dom, 'RetrefNum'));
        $authorization = trim((string) Xml::text($dom, 'AuthCode'));

        if ($code === '00' && $reason === '00') {
            return new Result(
                status: $success,
                order: $order,
                amount: $amount,
                transaction: $reference !== '' ? $reference : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $reference !== '' ? $reference : null,
            );
        }

        if ($code !== '' || $reason !== '') {
            $effective = $reason !== '' && $reason !== '00' ? $reason : $code;
            $description = $detail !== '' ? $detail : ($system !== '' ? $system : $message);
            $error = Codes::map($effective, $description !== '' ? $description : null);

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
            error: new Error(
                code: Code::UNAVAILABLE,
                detail: 'Tanınmayan Garanti BBVA yanıtı.',
            ),
        );
    }

    /**
     * Submit an XML request and parse the response.
     *
     * @param array<string, mixed> $payload
     */
    private function xml(array $payload, string $order, ?Money $amount = null): DOMDocument|Result
    {
        $xml = Xml::build('GVPSRequest', $payload);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
                body: 'data=' . rawurlencode($xml),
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
                    detail: 'Garanti BBVA XML yanıtı ayrıştırılamadı.',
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
        $order = self::field($callback, 'orderid');
        $received = self::field($callback, 'txnamount');
        $currency = self::field($callback, 'txncurrencycode');

        return $order === $pending->order
            && $received === (string) $pending->amount->amount
            && $currency === $pending->amount->currency->numeric();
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
