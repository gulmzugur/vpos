<?php

declare(strict_types=1);

namespace Vpos\Driver\PosNetV1;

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
 * Processes payments through PosNet V1.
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
    private const string VERSION = 'V100';

    private readonly string $merchant;
    private readonly string $terminal;
    private readonly string $posnet;
    private readonly string $secret;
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
        $this->merchant = $settings->string('merchant.id');
        $this->terminal = $settings->string('terminal.id');
        $this->posnet = $settings->string('posnet.id');
        $this->secret = $settings->string('secret.key');
        $this->partial = $settings->enabled('secure.partial');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
        $this->secure = $endpoints->require('3d');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'posnet_v1',
            fields: [
                new Field('merchantId', 'Üye İşyeri No (MerchantNo)', required: true, path: 'merchant.id'),
                new Field('terminalId', 'Terminal No (TerminalNo)', required: true, path: 'terminal.id'),
                new Field('posnetId', 'PosnetID', required: true, path: 'posnet.id'),
                new Field('secretKey', 'Şifreleme Anahtarı (Secret Key)', required: true, secret: true, path: 'secret.key'),
                new Field('allowHalf3D', 'Yarım 3D (MdStatus 2,3,4) Kabulü', required: false, type: 'bool', default: false, path: 'secure.partial'),
            ],
            capabilities: [
                Capability::THREEDS,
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
            throw new Config('PosNet V1 3D ödeme için returnUrl zorunludur.');
        }

        if (!$request->hosted && $request->card === null) {
            throw new Config('PosNet V1 3D ödeme için kart bilgisi zorunludur.');
        }

        $minor = (string) $request->amount->amount;
        $currency = self::currency($request->amount->currency);
        $installment = $request->installments > 1 ? str_pad((string) $request->installments, 2, '0', STR_PAD_LEFT) : '00';

        $inputs = [
            'MerchantNo' => $this->merchant,
            'TerminalNo' => $this->terminal,
            'PosnetID' => $this->posnet,
            'TransactionType' => $request->capture ? 'Sale' : 'Auth',
            'OrderId' => $request->order,
            'Amount' => $minor,
            'CurrencyCode' => $currency,
            'MerchantReturnURL' => $request->redirect,
            'InstallmentCount' => $installment,
            'Language' => strtolower($request->locale) === 'en' ? 'EN' : 'TR',
            'TxnState' => 'INITIAL',
            'OpenNewWindow' => '0',
        ];

        if ($request->card !== null && !$request->hosted) {
            $expiry = $request->card->yy() . $request->card->mm();
            $inputs['CardNo'] = $request->card->number;
            $inputs['ExpiredDate'] = $expiry;
            $inputs['Cvv'] = $request->card->cvv;
            $inputs['CardHolderName'] = $request->card->holder;
            $inputs['MacParams'] = 'MerchantNo:TerminalNo:CardNo:Cvc2:ExpireDate:Amount';
            $inputs['UseOOS'] = '0';
            $inputs['Mac'] = Signer::hash([
                $this->merchant,
                $this->terminal,
                $request->card->number,
                $request->card->cvv,
                $expiry,
                $minor,
            ], $this->secret);
        } else {
            $inputs['UseOOS'] = '1';
            $inputs['MacParams'] = 'MerchantNo:TerminalNo:Amount';
            $inputs['Mac'] = Signer::hash([
                $this->merchant,
                $this->terminal,
                $minor,
            ], $this->secret);
        }

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            context: [
                'installments' => $request->installments,
                'currency' => $currency,
            ],
        );

        return new Result(
            status: Status::ACTION,
            order: $request->order,
            amount: $request->amount,
            pending: $pending,
            action: Action::post($this->secure, $inputs),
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
                    remote: 'MAC_MISMATCH',
                    detail: 'PosNet V1 3D callback MAC verification failed.',
                ),
            );
        }

        $order = self::text($callback, 'OrderId');
        $received = self::text($callback, 'Amount');
        $currency = self::text($callback, 'CurrencyCode');
        $iso = self::currency($pending->amount->currency);

        if (
            $order !== $pending->order
            || $received !== (string) $pending->amount->amount
            || ($currency !== '' && $currency !== $iso)
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'Callback OrderId, Amount, or CurrencyCode mismatch.',
                ),
            );
        }

        $authentication = self::text($callback, 'MdStatus');
        if (!$this->accepted($authentication)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication !== '' ? $authentication : null,
                    detail: self::text($callback, 'ResponseDescription') ?: 'PosNet V1 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $transaction = self::text($callback, 'SecureTransactionId');
        $cavv = self::text($callback, 'CAVV');
        $eci = self::text($callback, 'ECI');
        $md = self::text($callback, 'MD');
        $installments = isset($pending->context['installments']) && is_int($pending->context['installments'])
            ? $pending->context['installments']
            : 1;

        $payload = [
            'ApiType' => 'JSON',
            'ApiVersion' => self::VERSION,
            'MerchantNo' => $this->merchant,
            'TerminalNo' => $this->terminal,
            'PaymentInstrumentType' => 'CARD',
            'IsEncrypted' => 'N',
            'IsTDSecureMerchant' => 'Y',
            'IsMailOrder' => 'N',
            'ThreeDSecureData' => [
                'SecureTransactionId' => $transaction,
                'CavvData' => $cavv,
                'Eci' => $eci,
                'MdStatus' => (int) $authentication,
                'MD' => $md,
            ],
            'MACParams' => 'MerchantNo:TerminalNo:SecureTransactionId:CavvData:Eci:MdStatus',
            'MAC' => Signer::hash([
                $this->merchant,
                $this->terminal,
                $transaction,
                $cavv,
                $eci,
                $authentication,
            ], $this->secret),
            'Amount' => $pending->amount->amount,
            'CurrencyCode' => $iso,
            'PointAmount' => 0,
            'OrderId' => $pending->order,
            'InstallmentCount' => $installments > 1 ? str_pad((string) $installments, 2, '0', STR_PAD_LEFT) : '00',
            'InstallmentType' => $installments > 1 ? 'Y' : 'N',
        ];

        $endpoint = $pending->capture ? 'Sale' : 'Auth';

        return $this->send(
            $endpoint,
            $payload,
            $pending->order,
            $pending->amount,
            $pending->capture ? Status::PAID : Status::AUTHORIZED,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $ref = $reference !== null ? trim($reference) : '';
        $payload = [
            'ApiType' => 'JSON',
            'ApiVersion' => self::VERSION,
            'MerchantNo' => $this->merchant,
            'TerminalNo' => $this->terminal,
            'MACParams' => 'MerchantNo:TerminalNo:ReferenceCode:OrderId',
            'MAC' => Signer::hash([$this->merchant, $this->terminal, $ref, $ref === '' ? $orderId : ''], $this->secret),
            'ReferenceCode' => $ref !== '' ? $ref : null,
            'OrderId' => $ref === '' ? $orderId : null,
            'TransactionType' => 'Sale',
        ];

        return $this->send('Reverse', $payload, $orderId, $amount, Status::CANCELLED);
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $ref = $reference !== null ? trim($reference) : '';
        $payload = [
            'ApiType' => 'JSON',
            'ApiVersion' => self::VERSION,
            'MerchantNo' => $this->merchant,
            'TerminalNo' => $this->terminal,
            'MACParams' => 'MerchantNo:TerminalNo:ReferenceCode:OrderId',
            'MAC' => Signer::hash([$this->merchant, $this->terminal, $ref, $ref === '' ? $orderId : ''], $this->secret),
            'ReferenceCode' => $ref !== '' ? $ref : null,
            'OrderId' => $ref === '' ? $orderId : null,
            'Amount' => $amount->amount,
            'CurrencyCode' => self::currency($amount->currency),
        ];

        return $this->send('Return', $payload, $orderId, $amount, Status::REFUNDED);
    }

    /**
     * Collect all or part of an authorized amount.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($reference === null || trim($reference) === '') {
            throw new Config('PosNet V1 kapama (Capture) işlemi için ReferenceCode (reference) zorunludur.');
        }

        if ($amount === null) {
            throw new Config('PosNet V1 kapama (Capture) işlemi için tutar zorunludur.');
        }

        $payload = [
            'ApiType' => 'JSON',
            'ApiVersion' => self::VERSION,
            'MerchantNo' => $this->merchant,
            'TerminalNo' => $this->terminal,
            'MACParams' => 'MerchantNo:TerminalNo',
            'MAC' => Signer::hash([$this->merchant, $this->terminal], $this->secret),
            'Amount' => $amount->amount,
            'CurrencyCode' => self::currency($amount->currency),
            'ReferenceCode' => trim($reference),
            'InstallmentCount' => '00',
            'InstallmentType' => 'N',
        ];

        return $this->send('Capture', $payload, $orderId, $amount, Status::PAID);
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $payload = [
            'ApiType' => 'JSON',
            'ApiVersion' => self::VERSION,
            'MerchantNo' => $this->merchant,
            'TerminalNo' => $this->terminal,
            'MACParams' => 'MerchantNo:TerminalNo',
            'MAC' => Signer::hash([$this->merchant, $this->terminal], $this->secret),
            'CipheredData' => null,
            'DealerData' => null,
            'IsEncrypted' => 'N',
            'PaymentFacilitatorData' => null,
            'OrderId' => $orderId,
        ];

        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . '/TransactionInquiry',
                headers: ['Content-Type' => 'application/json'],
                body: $body,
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

        try {
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new Result(
                status: Status::UNKNOWN,
                order: $orderId,
                error: new Error(
                    code: Code::UNAVAILABLE,
                    remote: (string) $response->status,
                    detail: 'PosNet V1 sorgu JSON yanıtı ayrıştırılamadı.',
                ),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $orderId,
                error: new Error(code: Code::UNAVAILABLE, detail: 'PosNet V1 sorgu yanıtı geçersiz.'),
            );
        }

        /** @var array<string, mixed> $decoded */
        $service = isset($decoded['ServiceResponseData']) && is_array($decoded['ServiceResponseData'])
            ? $decoded['ServiceResponseData']
            : $decoded;

        $code = self::text($service, 'ResponseCode');
        $description = self::text($service, 'ResponseDescription');

        if ($code === '0000') {
            $transactions = isset($decoded['TransactionData']) && is_array($decoded['TransactionData'])
                ? $decoded['TransactionData']
                : [];

            /** @var array<string, mixed>|null $selected */
            $selected = null;
            foreach ($transactions as $item) {
                if (!is_array($item)) {
                    continue;
                }
                /** @var array<string, mixed> $item */
                if ($selected === null) {
                    $selected = $item;
                }
                if (self::text($item, 'TransactionStatus') === '1') {
                    $selected = $item;
                    break;
                }
            }

            if ($selected === null) {
                return new Result(
                    status: Status::PENDING,
                    order: $orderId,
                    raw: $decoded,
                );
            }

            $type = strtolower(self::text($selected, 'TransactionType'));
            $status = match ($type) {
                'reverse', 'cancel' => Status::CANCELLED,
                'return', 'refund' => Status::REFUNDED,
                'auth' => Status::AUTHORIZED,
                default => Status::PAID,
            };

            $reference = self::text($selected, 'ReferenceCode');
            $authorization = self::text($selected, 'AuthCode');

            return new Result(
                status: $status,
                order: $orderId,
                transaction: $reference !== '' ? $reference : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $reference !== '' ? $reference : null,
                raw: $decoded,
            );
        }

        if ($code !== '') {
            $error = Codes::map($code, $description !== '' ? $description : null);

            return new Result(
                status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                order: $orderId,
                error: $error,
                raw: $decoded,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan PosNet V1 sorgu yanıtı.'),
            raw: $decoded,
        );
    }

    /**
     * Submit a payment without a 3D Secure challenge.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    private function direct(Request $request): Result
    {
        if ($request->card === null) {
            throw new Config('PosNet V1 Non-3D ödeme için kart bilgisi zorunludur.');
        }

        $expiry = $request->card->yy() . $request->card->mm();
        $minor = (string) $request->amount->amount;

        $payload = [
            'ApiType' => 'JSON',
            'ApiVersion' => self::VERSION,
            'MerchantNo' => $this->merchant,
            'TerminalNo' => $this->terminal,
            'MACParams' => 'MerchantNo:TerminalNo:CardNo:Cvc2:ExpireDate:Amount',
            'MAC' => Signer::hash([
                $this->merchant,
                $this->terminal,
                $request->card->number,
                $request->card->cvv,
                $expiry,
                $minor,
            ], $this->secret),
            'CardInformationData' => [
                'CardNo' => $request->card->number,
                'ExpireDate' => $expiry,
                'Cvc2' => $request->card->cvv,
                'CardHolderName' => $request->card->holder,
            ],
            'IsMailOrder' => 'N',
            'PaymentInstrumentType' => 'CARD',
            'Amount' => $request->amount->amount,
            'CurrencyCode' => self::currency($request->amount->currency),
            'OrderId' => $request->order,
            'InstallmentCount' => $request->installments > 1 ? str_pad((string) $request->installments, 2, '0', STR_PAD_LEFT) : '00',
            'InstallmentType' => $request->installments > 1 ? 'Y' : 'N',
        ];

        return $this->send(
            $request->capture ? 'Sale' : 'Auth',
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
        string $endpoint,
        array $payload,
        string $order,
        ?Money $amount,
        Status $success,
    ): Result {
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . '/' . $endpoint,
                headers: ['Content-Type' => 'application/json'],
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
                    detail: 'PosNet V1 JSON yanıtı ayrıştırılamadı.',
                ),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'PosNet V1 yanıtı geçersiz.'),
            );
        }

        /** @var array<string, mixed> $decoded */
        $service = isset($decoded['ServiceResponseData']) && is_array($decoded['ServiceResponseData'])
            ? $decoded['ServiceResponseData']
            : $decoded;

        $code = self::text($service, 'ResponseCode');
        $description = self::text($service, 'ResponseDescription');

        if ($code === '0000') {
            $reference = self::text($decoded, 'ReferenceCode');
            $authorization = self::text($decoded, 'AuthCode');

            return new Result(
                status: $success,
                order: $order,
                amount: $amount,
                transaction: $reference !== '' ? $reference : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $reference !== '' ? $reference : null,
                raw: $decoded,
            );
        }

        if ($code !== '') {
            $error = Codes::map($code, $description !== '' ? $description : null);

            return new Result(
                status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                order: $order,
                amount: $amount,
                error: $error,
                raw: $decoded,
            );
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $order,
            amount: $amount,
            error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan PosNet V1 yanıtı.'),
            raw: $decoded,
        );
    }

    /** Check whether the authentication status meets the configured policy. */
    private function accepted(string $authentication): bool
    {
        if ($authentication === '1') {
            return true;
        }

        return $this->partial && in_array($authentication, ['2', '3', '4'], true);
    }

    /** Format the currency for the provider. */
    private static function currency(Currency $currency): string
    {
        return match ($currency) {
            Currency::TRY => 'TL',
            Currency::USD => 'US',
            Currency::EUR => 'EU',
            Currency::GBP => 'GB',
            Currency::JPY => 'JP',
            Currency::RUB => 'RU',
            default => $currency->value,
        };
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
