<?php

declare(strict_types=1);

namespace Vpos\Driver\KuveytTurk;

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
use Vpos\Enum\Scheme;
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
 * Processes payments through Kuveyt Türk.
 *
 * @phpstan-import-type Settings from Provider
 */
final class Driver implements
    Contract\Driver,
    Contract\Payment\Complete,
    Contract\Payment\Query,
    Contract\Payment\Cancel,
    Contract\Payment\Refund
{
    private const string VERSION = 'TDV2.0.0';
    private const string SOAP = 'http://boa.net/BOA.Integration.VirtualPos/Service';

    private readonly string $merchant;
    private readonly string $customer;
    private readonly string $username;
    private readonly string $password;
    private readonly string $api;
    private readonly string $query;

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
        $this->customer = $settings->string('customer.id');
        $this->username = $settings->string('username');
        $this->password = $settings->string('password');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
        $this->query = $endpoints->optional('query') ?? $this->api;
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'kuveytturk',
            fields: [
                new Field('merchantId', 'Mağaza Kodu (MerchantId)', required: true, path: 'merchant.id'),
                new Field('customerId', 'Müşteri No (CustomerId)', required: true, path: 'customer.id'),
                new Field('username', 'API Kullanıcı Adı (UserName)', required: true),
                new Field('password', 'API Parolası (Password)', required: true, secret: true),
            ],
            capabilities: [
                Capability::THREEDS,
                Capability::CANCEL,
                Capability::REFUND,
                Capability::PARTIAL,
                Capability::QUERY,
            ],
            currencies: [
                Currency::TRY,
                Currency::USD,
                Currency::EUR,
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
            throw new Config('Kuveyt Türk sanal POS yalnızca 3D Secure akışını destekler.');
        }

        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('Kuveyt Türk 3D ödeme için returnUrl zorunludur.');
        }

        if ($request->card === null) {
            throw new Config('Kuveyt Türk 3D ödeme için kart bilgisi zorunludur.');
        }

        $minor = (string) $request->amount->amount;
        $currency = '0' . $request->amount->currency->numeric();
        $failure = $request->cancel ?? $request->redirect;

        $input = Signer::hashData(
            merchantId: $this->merchant,
            order: $request->order,
            amount: $minor,
            okUrl: $request->redirect,
            failUrl: $failure,
            username: $this->username,
            password: $this->password,
        );

        $type = match ($request->card->scheme()) {
            Scheme::TROY => 'Troy',
            Scheme::MASTERCARD => 'MasterCard',
            default => 'Visa',
        };

        $xml = Xml::build('KuveytTurkVPosMessage', [
            'APIVersion' => self::VERSION,
            'OkUrl' => $request->redirect,
            'FailUrl' => $failure,
            'HashData' => $input,
            'MerchantId' => $this->merchant,
            'CustomerId' => $this->customer,
            'UserName' => $this->username,
            'CardNumber' => $request->card->number,
            'CardExpireDateYear' => $request->card->yy(),
            'CardExpireDateMonth' => $request->card->mm(),
            'CardCVV2' => $request->card->cvv,
            'CardHolderName' => $request->card->holder,
            'CardType' => $type,
            'TransactionType' => 'Sale',
            'InstallmentCount' => $request->installments > 1 ? (string) $request->installments : '0',
            'Amount' => $minor,
            'DisplayAmount' => $minor,
            'CurrencyCode' => $currency,
            'MerchantOrderId' => $request->order,
            'TransactionSecurity' => '3',
            'DeviceData' => [
                'ClientIP' => $request->ip ?? '127.0.0.1',
                'DeviceChannel' => '02',
            ],
            'CardHolderData' => [
                'Email' => $request->email ?? 'musteri@example.com',
            ],
        ]);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . '/ThreeDModelPayGate',
                headers: ['Content-Type' => 'application/xml; charset=UTF-8'],
                body: $xml,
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

        if (trim($response->body) === '') {
            return new Result(
                status: Status::UNKNOWN,
                order: $request->order,
                amount: $request->amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Kuveyt Türk 3D yanıtı boş.'),
            );
        }

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            context: [
                'installments' => $request->installments,
                'currency' => $currency,
                'ip' => $request->ip ?? '127.0.0.1',
                // İmza için saklanan dönüş adreslerinin mevcut anahtarlarını koru.
                'okUrl' => $request->redirect,
                'failUrl' => $failure,
            ],
        );

        return new Result(
            status: Status::ACTION,
            order: $request->order,
            amount: $request->amount,
            pending: $pending,
            action: Action::html($response->body),
        );
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        $authorization = isset($callback['AuthenticationResponse']) && is_string($callback['AuthenticationResponse'])
            ? urldecode($callback['AuthenticationResponse'])
            : '';

        $authentication = Xml::parse($authorization);
        if ($authentication === null) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'INVALID_AUTH_XML',
                    detail: 'AuthenticationResponse XML geçersiz veya eksik.',
                ),
            );
        }

        $digest = trim((string) Xml::text($authentication, 'HashData'));
        $order = trim((string) Xml::text($authentication, 'MerchantOrderId'));
        $received = trim((string) Xml::text($authentication, 'Amount'));
        $currency = trim((string) Xml::text($authentication, 'CurrencyCode'));
        $success = $pending->context['okUrl'] ?? null;
        $success = is_string($success) ? $success : '';
        $failure = $pending->context['failUrl'] ?? null;
        $failure = is_string($failure) ? $failure : '';

        $expected = Signer::hashData(
            merchantId: $this->merchant,
            order: $pending->order,
            amount: (string) $pending->amount->amount,
            okUrl: $success,
            failUrl: $failure,
            username: $this->username,
            password: $this->password,
        );

        if ($digest === '' || !Signer::verifyHash($expected, $digest)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'HASH_MISMATCH',
                    detail: 'Kuveyt Türk 3D AuthenticationResponse HashData doğrulaması başarısız.',
                ),
            );
        }

        $iso = '0' . $pending->amount->currency->numeric();
        if (
            $order !== $pending->order
            || $received !== (string) $pending->amount->amount
            || ($currency !== '' && $currency !== $iso && $currency !== $pending->amount->currency->numeric())
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'AuthenticationResponse sipariş/tutar/para birimi uyuşmuyor.',
                ),
            );
        }

        $decision = trim((string) Xml::text($authentication, 'ResponseCode'));
        $md = trim((string) Xml::text($authentication, 'MD'));
        if ($decision !== '00' || $md === '') {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $decision !== '' ? $decision : null,
                    detail: trim((string) Xml::text($authentication, 'ResponseMessage')) ?: 'Kuveyt Türk 3D doğrulaması başarısız.',
                ),
            );
        }

        $installments = isset($pending->context['installments']) && is_int($pending->context['installments'])
            ? $pending->context['installments']
            : 1;
        $ip = isset($pending->context['ip']) && is_string($pending->context['ip']) ? $pending->context['ip'] : '127.0.0.1';
        $minor = (string) $pending->amount->amount;

        $signature = Signer::hashData(
            merchantId: $this->merchant,
            order: $pending->order,
            amount: $minor,
            okUrl: '',
            failUrl: '',
            username: $this->username,
            password: $this->password,
        );

        $xml = Xml::build('KuveytTurkVPosMessage', [
            'APIVersion' => self::VERSION,
            'HashData' => $signature,
            'MerchantId' => $this->merchant,
            'CustomerId' => $this->customer,
            'UserName' => $this->username,
            'CustomerIPAddress' => $ip,
            'TransactionType' => 'Sale',
            'InstallmentCount' => $installments > 1 ? (string) $installments : '0',
            'Amount' => $minor,
            'DisplayAmount' => $minor,
            'CurrencyCode' => $iso,
            'MerchantOrderId' => $pending->order,
            'TransactionSecurity' => '3',
            'KuveytTurkVPosAdditionalData' => [
                'AdditionalData' => [
                    'Key' => 'MD',
                    'Data' => $md,
                ],
            ],
        ]);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . '/ThreeDModelProvisionGate',
                headers: ['Content-Type' => 'application/xml; charset=UTF-8'],
                body: $xml,
            ));
        } catch (Network $e) {
            if ($e->timeout || $e->sent) {
                return new Result(
                    status: Status::UNKNOWN,
                    order: $pending->order,
                    amount: $pending->amount,
                    error: new Error(code: Code::UNAVAILABLE, detail: $e->getMessage()),
                );
            }

            throw $e;
        }

        $provision = Xml::parse($response->body);
        if ($provision === null) {
            return new Result(
                status: Status::UNKNOWN,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Kuveyt Türk provizyon XML yanıtı ayrıştırılamadı.'),
            );
        }

        return $this->provision($provision, $pending->order, $pending->amount);
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $decimal = $amount !== null ? (string) $amount->amount : '0';
        $currency = $amount !== null ? $amount->currency : Currency::TRY;
        $input = Signer::hashData($this->merchant, $orderId, $decimal, '', '', $this->username, $this->password);

        $dom = $this->soap('SaleReversal', [
            'IsFromExternalNetwork' => 'true',
            'BusinessKey' => '0',
            'ResourceId' => '0',
            'ActionId' => '0',
            'LanguageId' => '0',
            'CustomerId' => $this->customer,
            'MailOrTelephoneOrder' => 'true',
            'Amount' => $decimal,
            'MerchantId' => $this->merchant,
            'OrderId' => $reference ?? '0',
            'RRN' => '',
            'Stan' => '',
            'ProvisionNumber' => '',
            'VPosMessage' => [
                'MerchantId' => $this->merchant,
                'CustomerId' => $this->customer,
                'UserName' => $this->username,
                'APIVersion' => self::VERSION,
                'HashData' => $input,
                'TransactionType' => 'SaleReversal',
                'Amount' => $decimal,
                'DisplayAmount' => $decimal,
                'CancelAmount' => $decimal,
                'MerchantOrderId' => $orderId,
                'CurrencyCode' => '0' . $currency->numeric(),
                'TransactionSecurity' => '1',
            ],
        ], $orderId, $amount);

        if ($dom instanceof Result) {
            return $dom;
        }

        if (strtolower(trim((string) Xml::text($dom, 'Success'))) === 'true' && trim((string) Xml::text($dom, 'ResponseCode')) === '00') {
            return new Result(status: Status::CANCELLED, order: $orderId, amount: $amount);
        }

        $code = trim((string) Xml::text($dom, 'ResponseCode'));
        $msg = trim((string) Xml::text($dom, 'ResponseMessage')) ?: trim((string) Xml::text($dom, 'ErrorMessage'));

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map($code !== '' ? $code : null, $msg !== '' ? $msg : null),
        );
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $minor = (string) $amount->amount;
        $input = Signer::hashData($this->merchant, $orderId, $minor, '', '', $this->username, $this->password);

        $dom = $this->soap('PartialDrawback', [
            'IsFromExternalNetwork' => 'true',
            'BusinessKey' => '0',
            'ResourceId' => '0',
            'ActionId' => '0',
            'LanguageId' => '0',
            'CustomerId' => $this->customer,
            'MailOrTelephoneOrder' => 'true',
            'Amount' => $minor,
            'MerchantId' => $this->merchant,
            'OrderId' => $reference ?? '0',
            'RRN' => '',
            'Stan' => '',
            'ProvisionNumber' => '',
            'VPosMessage' => [
                'MerchantId' => $this->merchant,
                'CustomerId' => $this->customer,
                'UserName' => $this->username,
                'APIVersion' => self::VERSION,
                'HashData' => $input,
                'TransactionType' => 'PartialDrawback',
                'Amount' => $minor,
                'DisplayAmount' => '0',
                'CancelAmount' => $minor,
                'MerchantOrderId' => $orderId,
                'CurrencyCode' => '0' . $amount->currency->numeric(),
                'TransactionSecurity' => '1',
            ],
        ], $orderId, $amount);

        if ($dom instanceof Result) {
            return $dom;
        }

        if (strtolower(trim((string) Xml::text($dom, 'Success'))) === 'true' && trim((string) Xml::text($dom, 'ResponseCode')) === '00') {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount);
        }

        $code = trim((string) Xml::text($dom, 'ResponseCode'));
        $msg = trim((string) Xml::text($dom, 'ResponseMessage')) ?: trim((string) Xml::text($dom, 'ErrorMessage'));

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map($code !== '' ? $code : null, $msg !== '' ? $msg : null),
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $input = Signer::hashData($this->merchant, $orderId, '0', '', '', $this->username, $this->password);
        $now = gmdate('Y-m-d\TH:i:s');
        $start = gmdate('Y-m-d\TH:i:s', strtotime('-360 days'));

        $dom = $this->soap('GetMerchantOrderDetail', [
            'IsFromExternalNetwork' => 'true',
            'BusinessKey' => '0',
            'ResourceId' => '0',
            'ActionId' => '0',
            'LanguageId' => '0',
            'CustomerId' => $this->customer,
            'MailOrTelephoneOrder' => 'true',
            'Amount' => '0',
            'MerchantId' => $this->merchant,
            'MerchantOrderId' => $orderId,
            'OrderId' => '0',
            'StartDate' => $start,
            'EndDate' => $now,
            'TransactionType' => '0',
            'VPosMessage' => [
                'MerchantId' => $this->merchant,
                'CustomerId' => $this->customer,
                'UserName' => $this->username,
                'APIVersion' => self::VERSION,
                'HashData' => $input,
                'TransactionType' => 'GetMerchantOrderDetail',
                'Amount' => '0',
                'DisplayAmount' => '0',
                'CancelAmount' => '0',
                'MerchantOrderId' => $orderId,
                'CurrencyCode' => '0949',
                'TransactionSecurity' => '1',
            ],
        ], $orderId);

        if ($dom instanceof Result) {
            return $dom;
        }

        $status = trim((string) Xml::text($dom, 'OrderStatus'));
        $remote = trim((string) Xml::text($dom, 'OrderId'));
        if (strtolower(trim((string) Xml::text($dom, 'Success'))) === 'true' && ($status === '1' || trim((string) Xml::text($dom, 'ResponseCode')) === '00')) {
            return new Result(
                status: Status::PAID,
                order: $orderId,
                transaction: $remote !== '' ? $remote : null,
                auth: trim((string) Xml::text($dom, 'ProvisionNumber')) ?: null,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            error: new Error(code: Code::UNMAPPED, detail: trim((string) Xml::text($dom, 'ErrorMessage')) ?: null),
        );
    }

    /**
     * Call the provider's SOAP service.
     *
     * @param array<string, mixed> $fields
     */
    private function soap(string $action, array $fields, string $order, ?Money $amount = null): DOMDocument|Result
    {
        $inner = self::envelope($fields, 'ser');
        $xml = '<?xml version="1.0" encoding="utf-8"?>'
            . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ser="' . self::SOAP . '">'
            . '<soapenv:Body><ser:' . $action . '><ser:request>' . $inner . '</ser:request></ser:' . $action . '></soapenv:Body>'
            . '</soapenv:Envelope>';

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->query,
                headers: [
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'SOAPAction' => self::SOAP . '/IVirtualPosService/' . $action,
                ],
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Kuveyt Türk SOAP yanıtı ayrıştırılamadı.'),
            );
        }

        return $dom;
    }

    /**
     * Build the namespace-qualified XML request.
     *
     * @param array<string, mixed> $fields
     */
    private static function envelope(array $fields, string $prefix): string
    {
        $out = '';
        foreach ($fields as $key => $val) {
            if (is_array($val)) {
                /** @var array<string, mixed> $val */
                $out .= '<' . $prefix . ':' . $key . '>' . self::envelope($val, $prefix) . '</' . $prefix . ':' . $key . '>';
            } elseif (is_scalar($val)) {
                $out .= '<' . $prefix . ':' . $key . '>' . htmlspecialchars((string) $val, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</' . $prefix . ':' . $key . '>';
            }
        }

        return $out;
    }

    /** Map the authorization response to a payment result. */
    private function provision(DOMDocument $dom, string $order, Money $amount): Result
    {
        $code = trim((string) Xml::text($dom, 'ResponseCode'));
        $msg = trim((string) Xml::text($dom, 'ResponseMessage'));
        $remote = trim((string) Xml::text($dom, 'OrderId'));
        $authorization = trim((string) Xml::text($dom, 'ProvisionNumber'));
        $rrn = trim((string) Xml::text($dom, 'RRN'));

        if ($code === '00') {
            return new Result(
                status: Status::PAID,
                order: $order,
                amount: $amount,
                transaction: $remote !== '' ? $remote : ($rrn !== '' ? $rrn : null),
                auth: $authorization !== '' ? $authorization : null,
                reference: $rrn !== '' ? $rrn : ($remote !== '' ? $remote : null),
            );
        }

        if ($code !== '') {
            $error = Codes::map($code, $msg !== '' ? $msg : null);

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
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan Kuveyt Türk yanıtı.'),
        );
    }
}
