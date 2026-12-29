<?php

declare(strict_types=1);

namespace Vpos\Driver\Moka;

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
 * Processes payments through Moka United.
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
    private readonly string $dealer;
    private readonly string $username;
    private readonly string $password;
    private readonly string $api;

    /** @var array<string, true> */
    private array $completed = [];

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
        $this->dealer = $settings->string('dealer.code');
        $this->username = $settings->string('username');
        $this->password = $settings->string('password');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'moka',
            fields: [
                new Field('dealerCode', 'DealerCode (Bayi Kodu)', required: true, path: 'dealer.code'),
                new Field('username', 'Username (API Kullanıcı Adı)', required: true),
                new Field('password', 'Password (API Parolası)', required: true, secret: true),
            ],
            capabilities: [
                Capability::THREEDS,
                Capability::NONSECURE,
                Capability::PREAUTH,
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
        if ($request->card === null) {
            throw new Config('Moka United ödeme için kart bilgisi zorunludur.');
        }

        if ($request->secure && ($request->redirect === null || $request->redirect === '')) {
            throw new Config('Moka United 3D ödeme için returnUrl zorunludur.');
        }

        $sale = [
            'CardHolderFullName' => $request->card->holder,
            'CardNumber' => $request->card->number,
            'ExpMonth' => $request->card->mm(),
            'ExpYear' => (string) $request->card->year,
            'CvcNumber' => $request->card->cvv,
            'Amount' => $request->amount->format(),
            'Currency' => self::currency($request->amount->currency),
            'InstallmentNumber' => $request->installments > 1 ? $request->installments : 1,
            'ClientIP' => $request->ip ?? '127.0.0.1',
            'OtherTrxCode' => $request->order,
            'IsPoolPayment' => 0,
            'IsTokenized' => 0,
            'Software' => 'vpos',
            'IsPreAuth' => $request->capture ? 0 : 1,
        ];

        if ($request->secure) {
            $sale['ReturnHash'] = 1;
            $sale['RedirectType'] = 0;
            $sale['RedirectUrl'] = (string) $request->redirect;
        }

        $path = $request->secure ? '/PaymentDealer/DoDirectPaymentThreeD' : '/PaymentDealer/DoDirectPayment';
        $res = $this->json($path, $sale, $request->order, $request->amount);
        if ($res instanceof Result) {
            return $res;
        }

        $code = self::text($res, 'ResultCode');
        $data = isset($res['Data']) && is_array($res['Data']) ? $res['Data'] : [];
        /** @var array<string, mixed> $data */

        if (strtolower($code) === 'success') {
            if ($request->secure) {
                $redirect = self::text($data, 'Url');
                if ($redirect !== '') {
                    $pending = new Pending(
                        provider: $this->provider,
                        order: $request->order,
                        amount: $request->amount,
                        capture: $request->capture,
                        reference: self::text($data, 'CodeForHash') ?: null,
                    );

                    return new Result(
                        status: Status::ACTION,
                        order: $request->order,
                        amount: $request->amount,
                        pending: $pending,
                        action: Action::redirect($redirect),
                        raw: $res,
                    );
                }
            } elseif (($data['IsSuccessful'] ?? false) === true) {
                return new Result(
                    status: $request->capture ? Status::PAID : Status::AUTHORIZED,
                    order: $request->order,
                    amount: $request->amount,
                    transaction: self::text($data, 'VirtualPosOrderId') ?: null,
                    raw: $res,
                );
            }
        }

        return new Result(
            status: Status::DECLINED,
            order: $request->order,
            amount: $request->amount,
            error: Codes::map($code !== '' ? $code : null, self::text($res, 'ResultMessage') ?: null),
            raw: $res,
        );
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        $order = self::text($callback, 'OtherTrxCode') ?: self::text($callback, 'otherTrxCode');
        if ($order !== $pending->order) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'ORDER_MISMATCH',
                    detail: 'Moka 3D sipariş numarası uyuşmuyor.',
                ),
            );
        }

        $successful = strtolower(self::text($callback, 'isSuccessful')) === 'true';
        $digest = self::text($callback, 'hashValue');
        if ($pending->reference !== null && $pending->reference !== '') {
            if (!Signer::verifyReturnHash($pending->reference, $digest, $successful)) {
                return new Result(
                    status: Status::FAILED,
                    order: $pending->order,
                    amount: $pending->amount,
                    error: new Error(
                        code: Code::SIGNATURE,
                        remote: 'HASH_MISMATCH',
                        detail: 'Moka 3D hashValue doğrulaması başarısız.',
                    ),
                );
            }
        }

        $code = self::text($callback, 'resultCode');
        $message = self::text($callback, 'resultMessage');
        if (!$successful || $code !== '') {
            $error = Codes::map($code !== '' ? $code : '3D_FAIL', $message !== '' ? $message : null);

            return new Result(
                status: $error->code === Code::THREEDS ? Status::FAILED : Status::DECLINED,
                order: $pending->order,
                amount: $pending->amount,
                error: $error,
                raw: $callback,
            );
        }

        $identifier = self::text($callback, 'trxCode');
        $details = $this->json('/PaymentDealer/GetDealerPaymentTrxDetailList', [
            'PaymentId' => $identifier,
            'OtherTrxCode' => $pending->order,
        ], $pending->order, $pending->amount);

        if ($details instanceof Result) {
            return $details;
        }

        $data = isset($details['Data']) && is_array($details['Data']) ? $details['Data'] : [];
        /** @var array<string, mixed> $data */
        $detail = isset($data['PaymentDetail']) && is_array($data['PaymentDetail']) ? $data['PaymentDetail'] : [];
        /** @var array<string, mixed> $detail */

        $amount = self::text($detail, 'Amount');
        if ($amount !== '' && $amount !== $pending->amount->format()) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'AMOUNT_MISMATCH',
                    detail: 'Moka ödeme detayı tutarı uyuşmuyor.',
                ),
                raw: $details,
            );
        }

        $status = (int) self::text($detail, 'Status');
        $state = (int) self::text($detail, 'TrxStatus');
        if (
            strtolower(self::text($details, 'ResultCode')) === 'success'
            && ($data['IsSuccessful'] ?? false) === true
            && $status === 2
            && $state === 1
        ) {
            if (isset($this->completed[$pending->order])) {
                return new Result(
                    status: Status::FAILED,
                    order: $pending->order,
                    amount: $pending->amount,
                    error: new Error(
                        code: Code::HONOR,
                        remote: 'DUPLICATE_CALLBACK',
                        detail: 'Bu sipariş zaten onaylandı.',
                    ),
                    raw: $details,
                );
            }

            $this->completed[$pending->order] = true;

            return new Result(
                status: $pending->capture ? Status::PAID : Status::AUTHORIZED,
                order: $pending->order,
                amount: $pending->amount,
                transaction: $identifier !== '' ? $identifier : (self::text($detail, 'DealerPaymentId') ?: null),
                raw: $details,
            );
        }

        return new Result(
            status: Status::DECLINED,
            order: $pending->order,
            amount: $pending->amount,
            error: Codes::map(self::text($details, 'ResultCode') ?: null, self::text($details, 'ResultMessage') ?: null),
            raw: $details,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $res = $this->json('/PaymentDealer/DoVoid', [
            'VirtualPosOrderId' => $reference ?? '',
            'OtherTrxCode' => $orderId,
            'ClientIP' => '127.0.0.1',
            'VoidRefundReason' => 2,
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        $data = isset($res['Data']) && is_array($res['Data']) ? $res['Data'] : [];
        if (strtolower(self::text($res, 'ResultCode')) === 'success' && ($data['IsSuccessful'] ?? false) === true) {
            return new Result(status: Status::CANCELLED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($res, 'ResultCode') ?: null, self::text($res, 'ResultMessage') ?: null),
            raw: $res,
        );
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $res = $this->json('/PaymentDealer/DoCreateRefundRequest', [
            'VirtualPosOrderId' => $reference ?? '',
            'OtherTrxCode' => $orderId,
            'Amount' => $amount->format(),
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        $data = isset($res['Data']) && is_array($res['Data']) ? $res['Data'] : [];
        if (strtolower(self::text($res, 'ResultCode')) === 'success' && ($data['IsSuccessful'] ?? false) === true) {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($res, 'ResultCode') ?: null, self::text($res, 'ResultMessage') ?: null),
            raw: $res,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $res = $this->json('/PaymentDealer/GetDealerPaymentTrxDetailList', [
            'OtherTrxCode' => $orderId,
        ], $orderId);

        if ($res instanceof Result) {
            return $res;
        }

        $data = isset($res['Data']) && is_array($res['Data']) ? $res['Data'] : [];
        /** @var array<string, mixed> $data */
        $detail = isset($data['PaymentDetail']) && is_array($data['PaymentDetail']) ? $data['PaymentDetail'] : [];
        /** @var array<string, mixed> $detail */

        if (
            strtolower(self::text($res, 'ResultCode')) === 'success'
            && ($data['IsSuccessful'] ?? false) === true
            && (int) self::text($detail, 'Status') === 2
            && (int) self::text($detail, 'TrxStatus') === 1
        ) {
            return new Result(
                status: Status::PAID,
                order: $orderId,
                transaction: self::text($detail, 'DealerPaymentId') ?: null,
                raw: $res,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            error: new Error(code: Code::UNMAPPED, remote: self::text($res, 'ResultCode') ?: null, detail: self::text($res, 'ResultMessage') ?: null),
            raw: $res,
        );
    }

    /**
     * Send a JSON request and decode the provider response.
     *
     * @param array<string, mixed> $dealer
     * @return array<string, mixed>|Result
     */
    private function json(string $path, array $dealer, string $order, ?Money $amount = null): array|Result
    {
        $payload = [
            'PaymentDealerAuthentication' => [
                'DealerCode' => $this->dealer,
                'Username' => $this->username,
                'Password' => $this->password,
                'CheckKey' => Signer::checkKey($this->dealer, $this->username, $this->password),
            ],
            'PaymentDealerRequest' => $dealer,
        ];

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . $path,
                headers: ['Content-Type' => 'application/json; charset=utf-8'],
                body: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Moka JSON yanıtı ayrıştırılamadı.'),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Moka yanıtı geçersiz.'),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** Format the currency for the provider. */
    private static function currency(Currency $currency): string
    {
        return $currency === Currency::TRY ? 'TL' : $currency->value;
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
