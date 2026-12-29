<?php

declare(strict_types=1);

namespace Vpos\Driver\Msu;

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
use Vpos\Support\Sign;

/**
 * Processes payments through MSU.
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
    private readonly string $merchant;
    private readonly string $username;
    private readonly string $password;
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
        $this->merchant = $settings->string('merchant');
        $this->username = $settings->string('api.username');
        $this->password = $settings->string('api.password');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'msu',
            fields: [
                new Field('merchant', 'Üye İşyeri Kodu (MERCHANT)', required: true),
                new Field('merchantUser', 'API Kullanıcı Adı (MERCHANTUSER)', required: true, path: 'api.username'),
                new Field('merchantPassword', 'API Parolası (MERCHANTPASSWORD)', required: true, secret: true, path: 'api.password'),
            ],
            capabilities: [
                Capability::THREEDS,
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
        if (!$request->secure) {
            return $this->direct($request);
        }

        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('MSU 3D ödeme için returnUrl zorunludur.');
        }

        if ($request->card === null) {
            throw new Config('MSU 3D ödeme için kart bilgisi zorunludur.');
        }

        $session = $this->form([
            'ACTION' => 'SESSIONTOKEN',
            'MERCHANT' => $this->merchant,
            'MERCHANTUSER' => $this->username,
            'MERCHANTPASSWORD' => $this->password,
            'SESSIONTYPE' => 'PAYMENTSESSION',
            'MERCHANTPAYMENTID' => $request->order,
            'AMOUNT' => $request->amount->format(),
            'CURRENCY' => $request->amount->currency->value,
            'RETURNURL' => $request->redirect,
            'CUSTOMER' => $request->order,
            'CUSTOMERNAME' => $request->name ?? 'Musteri',
            'CUSTOMEREMAIL' => $request->email ?? 'musteri@example.com',
            'CUSTOMERIP' => $request->ip ?? '127.0.0.1',
            'LANGUAGE' => strtoupper($request->locale) === 'EN' ? 'EN' : 'TR',
        ], $request->order, $request->amount);

        if ($session instanceof Result) {
            return $session;
        }

        $code = self::text($session, 'responseCode');
        $token = self::text($session, 'sessionToken');
        if ($code !== '00' || $token === '') {
            return $this->failure($session, $request->order, $request->amount);
        }

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            reference: $token,
        );

        $fields = [
            'cardOwner' => $request->card->holder,
            'pan' => $request->card->number,
            'expiryMonth' => $request->card->mm(),
            'expiryYear' => (string) $request->card->year,
            'cvv' => $request->card->cvv,
        ];

        if ($request->installments > 1) {
            $fields['installmentCount'] = (string) $request->installments;
        }

        return new Result(
            status: Status::ACTION,
            order: $request->order,
            amount: $request->amount,
            pending: $pending,
            action: Action::post($this->api . '/post/sale3d/' . $token, $fields),
        );
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        $session = self::text($callback, 'sessionToken');
        $expected = (string) ($pending->reference ?? '');
        if ($expected === '' || !Sign::equals($expected, $session)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'SESSION_TOKEN_MISMATCH',
                    detail: 'MSU callback sessionToken doğrulaması başarısız.',
                ),
            );
        }

        $order = self::text($callback, 'merchantPaymentId');
        if ($order !== $pending->order) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'ORDER_MISMATCH',
                    detail: 'Callback merchantPaymentId uyuşmuyor.',
                ),
            );
        }

        $received = self::text($callback, 'amount');
        if ($received !== '') {
            try {
                if (!Money::of($received, $pending->amount->currency)->equals($pending->amount)) {
                    return new Result(
                        status: Status::FAILED,
                        order: $pending->order,
                        amount: $pending->amount,
                        error: new Error(code: Code::SIGNATURE, remote: 'AMOUNT_MISMATCH'),
                    );
                }
            } catch (InvalidArgumentException) {
                return new Result(
                    status: Status::FAILED,
                    order: $pending->order,
                    amount: $pending->amount,
                    error: new Error(code: Code::SIGNATURE, remote: 'AMOUNT_INVALID'),
                );
            }
        }

        $currency = self::text($callback, 'currency');
        if ($currency !== '' && strtoupper($currency) !== $pending->amount->currency->value) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(code: Code::SIGNATURE, remote: 'CURRENCY_MISMATCH'),
            );
        }

        $authentication = self::text($callback, 'mdStatus');
        if ($authentication !== '' && $authentication !== '1') {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication,
                    detail: self::text($callback, 'responseMsg') ?: 'MSU 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $code = self::text($callback, 'responseCode');
        if ($code !== '00') {
            return $this->failure($callback, $pending->order, $pending->amount);
        }

        // Sunucudan sunucuya QUERYTRANSACTION ile kesin teyit
        $verified = $this->form([
            'ACTION' => 'QUERYTRANSACTION',
            'MERCHANT' => $this->merchant,
            'MERCHANTUSER' => $this->username,
            'MERCHANTPASSWORD' => $this->password,
            'MERCHANTPAYMENTID' => $pending->order,
        ], $pending->order, $pending->amount);

        if ($verified instanceof Result) {
            return $verified;
        }

        if (self::text($verified, 'responseCode') !== '00') {
            return $this->failure($verified, $pending->order, $pending->amount);
        }

        $transactions = isset($verified['transactionList']) && is_array($verified['transactionList']) ? $verified['transactionList'] : [];
        $tx = $transactions !== [] && is_array($transactions[0]) ? $transactions[0] : $verified;

        $status = strtoupper(self::text($tx, 'transactionStatus'));
        if ($status !== '' && !in_array($status, ['AP', 'APPROVED', 'CAPTURED', 'PREAUTH'], true)) {
            return new Result(
                status: Status::DECLINED,
                order: $pending->order,
                amount: $pending->amount,
                error: Codes::map(self::text($tx, 'pgTranErrorCode') ?: self::text($verified, 'errorCode'), self::text($tx, 'pgTranErrorText')),
                raw: $verified,
            );
        }

        $transaction = self::text($tx, 'pgTranId') ?: self::text($callback, 'pgTranId');
        $authorization = self::text($tx, 'pgTranApprCode') ?: self::text($callback, 'pgTranApprCode');

        return new Result(
            status: $pending->capture ? Status::PAID : Status::AUTHORIZED,
            order: $pending->order,
            amount: $pending->amount,
            transaction: $transaction !== '' ? $transaction : null,
            auth: $authorization !== '' ? $authorization : null,
            reference: $transaction !== '' ? $transaction : null,
            raw: $verified,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $data = $this->form([
            'ACTION' => 'QUERYTRANSACTION',
            'MERCHANT' => $this->merchant,
            'MERCHANTUSER' => $this->username,
            'MERCHANTPASSWORD' => $this->password,
            'MERCHANTPAYMENTID' => $orderId,
        ], $orderId);

        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'responseCode') !== '00') {
            return $this->failure($data, $orderId, null);
        }

        $transactions = isset($data['transactionList']) && is_array($data['transactionList']) ? $data['transactionList'] : [];
        $tx = $transactions !== [] && is_array($transactions[0]) ? $transactions[0] : $data;
        $state = strtoupper(self::text($tx, 'transactionStatus'));

        $status = match ($state) {
            'AP', 'APPROVED', 'CAPTURED' => Status::PAID,
            'PREAUTH' => Status::AUTHORIZED,
            'VD', 'VOIDED' => Status::CANCELLED,
            'RF', 'REFUNDED' => Status::REFUNDED,
            default => Status::UNKNOWN,
        };

        $transaction = self::text($tx, 'pgTranId');

        return new Result(
            status: $status,
            order: $orderId,
            transaction: $transaction !== '' ? $transaction : null,
            reference: $transaction !== '' ? $transaction : null,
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
            throw new Config('MSU iptal (VOID) işlemi için PGTRANID (reference) zorunludur.');
        }

        $data = $this->form([
            'ACTION' => 'VOID',
            'MERCHANT' => $this->merchant,
            'MERCHANTUSER' => $this->username,
            'MERCHANTPASSWORD' => $this->password,
            'PGTRANID' => trim($reference),
        ], $orderId, $amount);

        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'responseCode') === '00') {
            return new Result(status: Status::CANCELLED, order: $orderId, amount: $amount, reference: trim($reference), raw: $data);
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
            throw new Config('MSU iade (REFUND) işlemi için PGTRANID (reference) zorunludur.');
        }

        $data = $this->form([
            'ACTION' => 'REFUND',
            'MERCHANT' => $this->merchant,
            'MERCHANTUSER' => $this->username,
            'MERCHANTPASSWORD' => $this->password,
            'PGTRANID' => trim($reference),
            'AMOUNT' => $amount->format(),
            'CURRENCY' => $amount->currency->value,
        ], $orderId, $amount);

        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'responseCode') === '00') {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, reference: trim($reference), raw: $data);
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
            throw new Config('MSU kapama (POSTAUTH) için PGTRANID (reference) zorunludur.');
        }

        if ($amount === null) {
            throw new Config('MSU kapama (POSTAUTH) için tutar zorunludur.');
        }

        $data = $this->form([
            'ACTION' => 'POSTAUTH',
            'MERCHANT' => $this->merchant,
            'MERCHANTUSER' => $this->username,
            'MERCHANTPASSWORD' => $this->password,
            'PGTRANID' => trim($reference),
            'AMOUNT' => $amount->format(),
            'CURRENCY' => $amount->currency->value,
        ], $orderId, $amount);

        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'responseCode') === '00') {
            return new Result(status: Status::PAID, order: $orderId, amount: $amount, reference: trim($reference), raw: $data);
        }

        return $this->failure($data, $orderId, $amount);
    }

    /**
     * Submit a payment without a 3D Secure challenge.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    private function direct(Request $request): Result
    {
        if ($request->card === null) {
            throw new Config('MSU Non-3D ödeme için kart bilgisi zorunludur.');
        }

        $params = [
            'ACTION' => $request->capture ? 'SALE' : 'PREAUTH',
            'MERCHANT' => $this->merchant,
            'MERCHANTUSER' => $this->username,
            'MERCHANTPASSWORD' => $this->password,
            'MERCHANTPAYMENTID' => $request->order,
            'AMOUNT' => $request->amount->format(),
            'CURRENCY' => $request->amount->currency->value,
            'PAN' => $request->card->number,
            'EXPIRYMONTH' => $request->card->mm(),
            'EXPIRYYEAR' => (string) $request->card->year,
            'CVV' => $request->card->cvv,
            'NAMEONCARD' => $request->card->holder,
            'CUSTOMER' => $request->order,
            'CUSTOMERNAME' => $request->name ?? 'Musteri',
            'CUSTOMEREMAIL' => $request->email ?? 'musteri@example.com',
            'CUSTOMERIP' => $request->ip ?? '127.0.0.1',
        ];

        if ($request->installments > 1) {
            $params['INSTALLMENTS'] = (string) $request->installments;
        }

        $data = $this->form($params, $request->order, $request->amount);
        if ($data instanceof Result) {
            return $data;
        }

        if (self::text($data, 'responseCode') === '00') {
            $transaction = self::text($data, 'pgTranId');

            return new Result(
                status: $request->capture ? Status::PAID : Status::AUTHORIZED,
                order: $request->order,
                amount: $request->amount,
                transaction: $transaction !== '' ? $transaction : null,
                auth: self::text($data, 'pgTranApprCode') ?: null,
                reference: $transaction !== '' ? $transaction : null,
                raw: $data,
            );
        }

        return $this->failure($data, $request->order, $request->amount);
    }

    /**
     * Translate a failed operation into a payment result.
     *
     * @param array<string, mixed> $data
     */
    private function failure(array $data, string $order, ?Money $amount): Result
    {
        $code = self::text($data, 'pgTranErrorCode') ?: self::text($data, 'errorCode') ?: self::text($data, 'responseCode');
        $msg = self::text($data, 'pgTranErrorText') ?: self::text($data, 'errorMsg') ?: self::text($data, 'responseMsg');

        if ($code === '') {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan MSU yanıtı.'),
                raw: $data,
            );
        }

        $error = Codes::map($code, $msg !== '' ? $msg : null);

        return new Result(
            status: $error->code === Code::CONFIG || $error->code === Code::THREEDS
                ? Status::FAILED
                : Status::DECLINED,
            order: $order,
            amount: $amount,
            error: $error,
            raw: $data,
        );
    }

    /**
     * Submit form fields and parse the provider response.
     *
     * @param array<string, string> $params
     * @return array<string, mixed>|Result
     */
    private function form(array $params, string $order, ?Money $amount = null): array|Result
    {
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
                    detail: 'MSU JSON yanıtı ayrıştırılamadı.',
                ),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'MSU yanıtı geçersiz.'),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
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
