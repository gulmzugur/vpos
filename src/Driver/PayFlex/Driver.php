<?php

declare(strict_types=1);

namespace Vpos\Driver\PayFlex;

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
use Vpos\Support\Sign;
use Vpos\Support\Xml;

/**
 * Processes payments through PayFlex.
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
    private readonly string $password;
    private readonly string $terminal;
    private readonly string $api;
    private readonly string $secure;
    private readonly ?string $query;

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
        $this->password = $settings->string('password');
        $this->terminal = $settings->string('terminal.number');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = $endpoints->require('api');
        $this->secure = $endpoints->require('3d');
        $this->query = $endpoints->optional('query');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'payflex',
            fields: [
                new Field('merchantId', 'Üye İşyeri No (MerchantId)', required: true, path: 'merchant.id'),
                new Field('password', 'Üye İşyeri Parolası (Password)', required: true, secret: true),
                new Field('terminalNo', 'Terminal No (TerminalNo)', required: true, path: 'terminal.number'),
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
            throw new Config('PayFlex / VakıfBank 3D ödeme için returnUrl zorunludur.');
        }

        if ($request->card === null) {
            throw new Config('PayFlex / VakıfBank 3D ödeme için kart bilgisi zorunludur.');
        }

        $verification = bin2hex(random_bytes(16));
        $fields = [
            'MerchantId' => $this->merchant,
            'MerchantPassword' => $this->password,
            'VerifyEnrollmentRequestId' => $verification,
            'Pan' => $request->card->number,
            'ExpiryDate' => $request->card->yy() . $request->card->mm(),
            'PurchaseAmount' => $request->amount->format(),
            'Currency' => $request->amount->currency->numeric(),
            'SuccessUrl' => $request->redirect,
            'FailureUrl' => $request->cancel ?? $request->redirect,
            'SessionInfo' => $request->order,
            'Language' => strtolower($request->locale) === 'en' ? 'en-US' : 'tr-TR',
            'BrowserIpAddress' => $request->ip ?? '127.0.0.1',
        ];

        if ($request->installments > 1) {
            $fields['InstallmentCount'] = (string) $request->installments;
        }

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->secure,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
                body: http_build_query($fields),
            ));
        } catch (Network $e) {
            if ($e->timeout || $e->sent) {
                return new Result(
                    status: Status::UNKNOWN,
                    order: $request->order,
                    amount: $request->amount,
                    error: new Error(code: Code::UNAVAILABLE, detail: $e->getMessage()),
                );
            }

            throw $e;
        }

        $dom = Xml::parse($response->body);
        if ($dom === null) {
            return new Result(
                status: Status::UNKNOWN,
                order: $request->order,
                amount: $request->amount,
                error: new Error(code: Code::UNAVAILABLE, detail: '3D Enrollment XML yanıtı ayrıştırılamadı.'),
            );
        }

        $status = trim((string) Xml::text($dom, 'Status'));
        $challenge = trim((string) Xml::text($dom, 'ACSUrl'));
        $enrollment = trim((string) Xml::text($dom, 'PaReq'));
        $redirect = trim((string) Xml::text($dom, 'TermUrl'));
        $md = trim((string) Xml::text($dom, 'MD'));

        if ($status === 'Y' && $challenge !== '' && $enrollment !== '') {
            $pending = new Pending(
                provider: $this->provider,
                order: $request->order,
                amount: $request->amount,
                capture: $request->capture,
                reference: $verification,
                context: [
                    'installments' => $request->installments,
                    'ip' => $request->ip ?? '127.0.0.1',
                ],
            );

            return new Result(
                status: Status::ACTION,
                order: $request->order,
                amount: $request->amount,
                pending: $pending,
                action: Action::post($challenge, [
                    'PaReq' => $enrollment,
                    'TermUrl' => $redirect,
                    'MD' => $md,
                ]),
            );
        }

        $code = trim((string) Xml::text($dom, 'MessageErrorCode'));
        $message = trim((string) Xml::text($dom, 'ErrorMessage'));

        return new Result(
            status: Status::FAILED,
            order: $request->order,
            amount: $request->amount,
            error: new Error(
                code: Code::THREEDS,
                remote: $code !== '' ? $code : ($status !== '' ? $status : null),
                detail: $message !== '' ? $message : 'Kart 3D Secure doğrulamasına katılmadı.',
            ),
        );
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        $verification = self::text($callback, 'VerifyEnrollmentRequestId');
        $expected = (string) ($pending->reference ?? '');

        if ($expected === '' || !Sign::equals($expected, $verification)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'VERIFY_ID_MISMATCH',
                    detail: 'VerifyEnrollmentRequestId doğrulaması başarısız.',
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
                    detail: 'Callback SessionInfo, PurchAmount veya PurchCurrency uyuşmuyor.',
                ),
            );
        }

        $status = self::text($callback, 'Status');
        if ($status !== 'Y') {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $status !== '' ? $status : null,
                    detail: 'PayFlex / VakıfBank 3D doğrulaması başarısız.',
                ),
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
            'MerchantId' => $this->merchant,
            'Password' => $this->password,
            'TerminalNo' => $this->terminal,
            'TransactionType' => $pending->capture ? 'Sale' : 'Auth',
            'CurrencyAmount' => $pending->amount->format(),
            'CurrencyCode' => $pending->amount->currency->numeric(),
            'ECI' => self::text($callback, 'Eci'),
            'CAVV' => self::text($callback, 'Cavv'),
            'MpiTransactionId' => $verification,
            'OrderId' => $pending->order,
            'ClientIp' => $ip,
            'TransactionDeviceSource' => '0',
        ];

        if ($installments > 1) {
            $payload['NumberOfInstallments'] = (string) $installments;
        }

        return $this->send(
            $payload,
            $pending->order,
            $pending->amount,
            $pending->capture ? Status::PAID : Status::AUTHORIZED,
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
            throw new Config('PayFlex / VakıfBank iptal işlemi için ReferenceTransactionId (reference) zorunludur.');
        }

        return $this->send([
            'MerchantId' => $this->merchant,
            'Password' => $this->password,
            'TransactionType' => 'Cancel',
            'ReferenceTransactionId' => trim($reference),
            'ClientIp' => '127.0.0.1',
        ], $orderId, $amount, Status::CANCELLED);
    }

    /**
     * Return the requested amount to the payer.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        if ($reference === null || trim($reference) === '') {
            throw new Config('PayFlex / VakıfBank iade işlemi için ReferenceTransactionId (reference) zorunludur.');
        }

        return $this->send([
            'MerchantId' => $this->merchant,
            'Password' => $this->password,
            'TransactionType' => 'Refund',
            'CurrencyAmount' => $amount->format(),
            'ReferenceTransactionId' => trim($reference),
            'ClientIp' => '127.0.0.1',
        ], $orderId, $amount, Status::REFUNDED);
    }

    /**
     * Collect all or part of an authorized amount.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($reference === null || trim($reference) === '') {
            throw new Config('PayFlex / VakıfBank kapama (Capture) işlemi için ReferenceTransactionId (reference) zorunludur.');
        }

        if ($amount === null) {
            throw new Config('PayFlex / VakıfBank kapama (Capture) işlemi için tutar zorunludur.');
        }

        return $this->send([
            'MerchantId' => $this->merchant,
            'Password' => $this->password,
            'TerminalNo' => $this->terminal,
            'TransactionType' => 'Capture',
            'ReferenceTransactionId' => trim($reference),
            'CurrencyAmount' => $amount->format(),
            'CurrencyCode' => $amount->currency->numeric(),
            'ClientIp' => '127.0.0.1',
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
            throw new Config('PayFlex / VakıfBank Non-3D ödeme için kart bilgisi zorunludur.');
        }

        $payload = [
            'MerchantId' => $this->merchant,
            'Password' => $this->password,
            'TerminalNo' => $this->terminal,
            'TransactionType' => $request->capture ? 'Sale' : 'Auth',
            'CurrencyAmount' => $request->amount->format(),
            'CurrencyCode' => $request->amount->currency->numeric(),
            'Pan' => $request->card->number,
            'Cvv' => $request->card->cvv,
            'Expiry' => $request->card->year . $request->card->mm(),
            'OrderId' => $request->order,
            'ClientIp' => $request->ip ?? '127.0.0.1',
            'TransactionDeviceSource' => '0',
        ];

        if ($request->installments > 1) {
            $payload['NumberOfInstallments'] = (string) $request->installments;
        }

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
        $xml = Xml::build('VposRequest', $payload);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
                body: 'prmstr=' . rawurlencode($xml),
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
                    detail: 'VposResponse XML ayrıştırılamadı.',
                ),
            );
        }

        return $this->response($dom, $order, $amount, $success);
    }

    /**
     * Look up the provider's current status for an order.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function query(string $orderId): Result
    {
        if ($this->query === null) {
            throw new Config(sprintf('"%s" için sorgulama (query) uç noktası tanımlı değil.', $this->provider));
        }

        $xml = Xml::build('SearchRequest', [
            'MerchantCriteria' => [
                'HostMerchantId' => $this->merchant,
                'MerchantPassword' => $this->password,
            ],
            'TransactionCriteria' => [
                'TransactionId' => '',
                'OrderId' => $orderId,
                'AuthCode' => '',
            ],
        ]);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->query,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query(['prmstr' => $xml]),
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

        $dom = Xml::parse($response->body);
        if ($dom === null) {
            return new Result(
                status: Status::UNKNOWN,
                order: $orderId,
                error: new Error(
                    code: Code::UNAVAILABLE,
                    remote: (string) $response->status,
                    detail: 'PayFlex SearchResponse XML ayrıştırılamadı.',
                ),
            );
        }

        $decision = trim((string) Xml::text($dom, 'ResponseCode'));
        $message = trim((string) Xml::text($dom, 'ResponseMessage'));

        if ($decision !== '0000') {
            if ($decision !== '') {
                $error = Codes::map($decision, $message !== '' ? $message : null);

                return new Result(
                    status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                    order: $orderId,
                    error: $error,
                );
            }

            return new Result(
                status: Status::UNKNOWN,
                order: $orderId,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan PayFlex sorgu yanıtı.'),
            );
        }

        $transactions = $dom->getElementsByTagName('TransactionSearchResultInfo');
        $element = $transactions->length > 0 ? $transactions->item($transactions->length - 1) : null;
        if ($element === null) {
            return new Result(
                status: Status::PENDING,
                order: $orderId,
            );
        }

        $get = static function (string $tag) use ($element): string {
            $nodes = $element->getElementsByTagName($tag);

            return $nodes->length > 0 ? trim((string) $nodes->item(0)?->textContent) : '';
        };

        $result = $get('ResultCode');
        $host = $get('HostResultCode');
        $detail = $get('ResponseMessage');
        $transaction = $get('TransactionId');
        $authorization = $get('AuthCode');
        $rrn = $get('Rrn');
        $type = strtolower($get('TransactionType'));

        $cancelled = strtolower($get('IsCanceled')) === 'true' || strtolower($get('IsReversed')) === 'true';
        $refunded = strtolower($get('IsRefunded')) === 'true';

        if ($result === '0000') {
            $status = match (true) {
                $cancelled => Status::CANCELLED,
                $refunded => Status::REFUNDED,
                $type === 'auth' => Status::AUTHORIZED,
                default => Status::PAID,
            };

            return new Result(
                status: $status,
                order: $orderId,
                transaction: $transaction !== '' ? $transaction : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $transaction !== '' ? $transaction : ($rrn !== '' ? $rrn : null),
            );
        }

        $code = $host !== '' ? $host : $result;
        if ($code !== '') {
            $error = Codes::map($code, $detail !== '' ? $detail : null);

            return new Result(
                status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                order: $orderId,
                transaction: $transaction !== '' ? $transaction : null,
                error: $error,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan PayFlex işlem sonucu.'),
        );
    }

    /** Convert the provider response into a payment result. */
    private function response(
        DOMDocument $dom,
        string $order,
        ?Money $amount,
        Status $success,
    ): Result {
        $code = trim((string) Xml::text($dom, 'ResultCode'));
        $detail = trim((string) Xml::text($dom, 'ResultDetail'));
        $transaction = trim((string) Xml::text($dom, 'TransactionId'));
        $authorization = trim((string) Xml::text($dom, 'AuthCode'));
        $rrn = trim((string) Xml::text($dom, 'Rrn'));

        if ($code === '0000') {
            return new Result(
                status: $success,
                order: $order,
                amount: $amount,
                transaction: $transaction !== '' ? $transaction : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $transaction !== '' ? $transaction : ($rrn !== '' ? $rrn : null),
            );
        }

        if ($code !== '') {
            $error = Codes::map($code, $detail !== '' ? $detail : null);

            return new Result(
                status: $error->code === Code::CONFIG || $error->code === Code::THREEDS
                    ? Status::FAILED
                    : Status::DECLINED,
                order: $order,
                amount: $amount,
                error: $error,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $order,
            amount: $amount,
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan PayFlex / VakıfBank yanıtı.'),
        );
    }

    /**
     * Compare callback details with the pending payment.
     *
     * @param array<string, mixed> $callback
     */
    private function matches(Pending $pending, array $callback): bool
    {
        $session = self::text($callback, 'SessionInfo');
        $amount = self::text($callback, 'PurchAmount');
        $currency = self::text($callback, 'PurchCurrency');

        if ($session !== '' && $session !== $pending->order) {
            return false;
        }

        if ($currency !== '' && $currency !== $pending->amount->currency->numeric()) {
            return false;
        }

        if ($amount !== '') {
            // PayFlex PurchAmount bazen kuruş cinsinden tam sayı (14990) bazen ondalıklı (149.90) gelebilir
            if (ctype_digit($amount) && $pending->amount->currency->precision() > 0 && $amount === (string) $pending->amount->amount) {
                return true;
            }

            try {
                $parsed = Money::of($amount, $pending->amount->currency);
                if (!$parsed->equals($pending->amount)) {
                    return false;
                }
            } catch (InvalidArgumentException) {
                return false;
            }
        }

        return true;
    }

    /**
     * Read a scalar response field as text.
     *
     * @param array<string, mixed> $data
     */
    private static function text(array $data, string $key): string
    {
        if (isset($data[$key]) && is_scalar($data[$key])) {
            return trim((string) $data[$key]);
        }

        $lower = strtolower($key);
        foreach ($data as $k => $v) {
            if (strtolower($k) === $lower && is_scalar($v)) {
                return trim((string) $v);
            }
        }

        return '';
    }
}
