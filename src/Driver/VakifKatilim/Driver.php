<?php

declare(strict_types=1);

namespace Vpos\Driver\VakifKatilim;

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
 * Processes payments through Vakıf Katılım.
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
    private const string VERSION = '1.0.0';

    private readonly string $merchant;
    private readonly string $customer;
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
        $this->merchant = $settings->string('merchant.id');
        $this->customer = $settings->string('customer.id');
        $this->username = $settings->string('username');
        $this->password = $settings->string('password');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'vakif_katilim',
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
        if (!$request->secure) {
            throw new Config('Vakıf Katılım sürücüsü 3D Secure akışı ile çalışır.');
        }

        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('Vakıf Katılım 3D ödeme için returnUrl zorunludur.');
        }

        if ($request->card === null) {
            throw new Config('Vakıf Katılım 3D ödeme için kart bilgisi zorunludur.');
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

        $xml = Xml::build('VPosMessage', [
            'APIVersion' => self::VERSION,
            'HashPassword' => Signer::hashPassword($this->password),
            'HashData' => $input,
            'MerchantId' => $this->merchant,
            'CustomerId' => $this->customer,
            'UserName' => $this->username,
            'TransactionSecurity' => '3',
            'InstallmentCount' => $request->installments > 1 ? (string) $request->installments : '0',
            'Amount' => $minor,
            'DisplayAmount' => $minor,
            'FECCurrencyCode' => $currency,
            'MerchantOrderId' => $request->order,
            'OkUrl' => $request->redirect,
            'FailUrl' => $failure,
            'CardHolderName' => $request->card->holder,
            'CardNumber' => $request->card->number,
            'CardExpireDateYear' => $request->card->yy(),
            'CardExpireDateMonth' => $request->card->mm(),
            'CardCVV2' => $request->card->cvv,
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Vakıf Katılım 3D yanıtı boş.'),
            );
        }

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            context: [
                'installments' => $request->installments,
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
                    detail: 'Vakıf Katılım 3D HashData doğrulaması başarısız.',
                ),
            );
        }

        if ($order !== $pending->order || $received !== (string) $pending->amount->amount) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'AuthenticationResponse sipariş veya tutar uyuşmuyor.',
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
                    detail: trim((string) Xml::text($authentication, 'ResponseMessage')) ?: 'Vakıf Katılım 3D doğrulaması başarısız.',
                ),
            );
        }

        $installments = isset($pending->context['installments']) && is_int($pending->context['installments'])
            ? $pending->context['installments']
            : 1;
        $minor = (string) $pending->amount->amount;

        $signature = Signer::hashData(
            merchantId: $this->merchant,
            order: $pending->order,
            amount: $minor,
            okUrl: $success,
            failUrl: $failure,
            username: $this->username,
            password: $this->password,
        );

        $provision = Xml::build('VPosMessage', [
            'APIVersion' => self::VERSION,
            'OkUrl' => $success,
            'FailUrl' => $failure,
            'HashData' => $signature,
            'MerchantId' => $this->merchant,
            'CustomerId' => $this->customer,
            'UserName' => $this->username,
            'InstallmentCount' => $installments > 1 ? (string) $installments : '0',
            'Amount' => $minor,
            'MerchantOrderId' => $pending->order,
            'TransactionSecurity' => '3',
            'AdditionalData' => [
                'AdditionalDataList' => [
                    'VPosAdditionalData' => [
                        'Key' => 'MD',
                        'Data' => $md,
                    ],
                ],
            ],
        ]);

        return $this->post('ThreeDModelProvisionGate', $provision, $pending->order, $pending->amount, Status::PAID);
    }

    /**
     * Void the original transaction.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($reference === null || trim($reference) === '') {
            throw new Config('Vakıf Katılım iptal (SaleReversal) için OrderId (reference) zorunludur.');
        }

        $decimal = $amount !== null ? (string) $amount->amount : '0';
        $xml = Xml::build('SaleReversal', [
            'MerchantId' => $this->merchant,
            'CustomerId' => $this->customer,
            'UserName' => $this->username,
            'HashPassword' => Signer::hashPassword($this->password),
            'HashData' => Signer::hashData($this->merchant, $orderId, $decimal, '', '', $this->username, $this->password),
            'MerchantOrderId' => $orderId,
            'OrderId' => trim($reference),
            'Amount' => $decimal,
        ]);

        return $this->post('SaleReversal', $xml, $orderId, $amount, Status::CANCELLED);
    }

    /**
     * Return the requested amount to the payer.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        if ($reference === null || trim($reference) === '') {
            throw new Config('Vakıf Katılım iade (PartialDrawBack) için OrderId (reference) zorunludur.');
        }

        $minor = (string) $amount->amount;
        $xml = Xml::build('PartialDrawBack', [
            'MerchantId' => $this->merchant,
            'CustomerId' => $this->customer,
            'UserName' => $this->username,
            'HashPassword' => Signer::hashPassword($this->password),
            'HashData' => Signer::hashData($this->merchant, $orderId, $minor, '', '', $this->username, $this->password),
            'MerchantOrderId' => $orderId,
            'OrderId' => trim($reference),
            'Amount' => $minor,
        ]);

        return $this->post('PartialDrawBack', $xml, $orderId, $amount, Status::REFUNDED);
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $xml = Xml::build('VPosTransactionRequestContract', [
            'MerchantId' => $this->merchant,
            'CustomerId' => $this->customer,
            'UserName' => $this->username,
            'HashData' => Signer::hashData($this->merchant, $orderId, '', '', '', $this->username, $this->password),
            'MerchantOrderId' => $orderId,
        ]);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . '/SelectOrderByMerchantOrderId',
                headers: ['Content-Type' => 'application/xml; charset=UTF-8'],
                body: $xml,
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Vakıf Katılım sorgu XML yanıtı ayrıştırılamadı.'),
            );
        }

        $code = trim((string) Xml::text($dom, 'ResponseCode'));
        $msg = trim((string) Xml::text($dom, 'ResponseMessage'));

        if ($code === '00') {
            $contracts = $dom->getElementsByTagName('OrderContract');
            $contract = $contracts->length > 0 ? $contracts->item(0) : null;
            if ($contract === null) {
                return new Result(
                    status: Status::PENDING,
                    order: $orderId,
                );
            }

            $get = static function (string $tag) use ($contract): string {
                $nodes = $contract->getElementsByTagName($tag);

                return $nodes->length > 0 ? trim((string) $nodes->item(0)?->textContent) : '';
            };

            $decision = $get('ResponseCode');
            $explanation = $get('ResponseExplain');
            $remote = $get('OrderId');
            $authorization = $get('ProvNumber');
            $rrn = $get('RRN');
            $latest = $get('LastOrderStatus');
            if ($latest === '') {
                $latest = $get('OrderStatus');
            }

            if ($decision !== '' && $decision !== '00') {
                $error = Codes::map($decision, $explanation !== '' ? $explanation : null);

                return new Result(
                    status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                    order: $orderId,
                    transaction: $remote !== '' ? $remote : null,
                    error: $error,
                );
            }

            $status = match ($latest) {
                '1' => Status::PAID,
                '4' => Status::REFUNDED,
                '5' => Status::PARTIAL,
                '6' => Status::CANCELLED,
                default => Status::PENDING,
            };

            return new Result(
                status: $status,
                order: $orderId,
                transaction: $remote !== '' ? $remote : ($rrn !== '' ? $rrn : null),
                auth: $authorization !== '' ? $authorization : null,
                reference: $remote !== '' ? $remote : ($rrn !== '' ? $rrn : null),
            );
        }

        if ($code !== '') {
            $error = Codes::map($code, $msg !== '' ? $msg : null);

            return new Result(
                status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                order: $orderId,
                error: $error,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan Vakıf Katılım sorgu yanıtı.'),
        );
    }

    /** Send the XML request to the selected endpoint. */
    private function post(
        string $endpoint,
        string $xml,
        string $order,
        ?Money $amount,
        Status $success,
    ): Result {
        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . '/' . $endpoint,
                headers: ['Content-Type' => 'application/xml; charset=UTF-8'],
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Vakıf Katılım XML yanıtı ayrıştırılamadı.'),
            );
        }

        return $this->response($dom, $order, $amount, $success);
    }

    /** Convert the provider response into a payment result. */
    private function response(
        DOMDocument $dom,
        string $order,
        ?Money $amount,
        Status $success,
    ): Result {
        $code = trim((string) Xml::text($dom, 'ResponseCode'));
        $msg = trim((string) Xml::text($dom, 'ResponseMessage'));
        $remote = trim((string) Xml::text($dom, 'OrderId'));
        $authorization = trim((string) Xml::text($dom, 'ProvisionNumber'));
        $rrn = trim((string) Xml::text($dom, 'RRN'));

        if ($code === '00') {
            return new Result(
                status: $success,
                order: $order,
                amount: $amount,
                transaction: $remote !== '' ? $remote : ($rrn !== '' ? $rrn : null),
                auth: $authorization !== '' ? $authorization : null,
                reference: $remote !== '' ? $remote : ($rrn !== '' ? $rrn : null),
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
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan Vakıf Katılım yanıtı.'),
        );
    }
}
