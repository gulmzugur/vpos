<?php

declare(strict_types=1);

namespace Vpos\Driver\PosNet;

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
 * Processes payments through PosNet.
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
    private readonly string $terminal;
    private readonly string $posnet;
    private readonly string $key;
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
        $this->key = $settings->string('encryption.key');
        $this->partial = $settings->enabled('secure.partial');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = $endpoints->require('api');
        $this->secure = $endpoints->require('3d');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'posnet',
            fields: [
                new Field('merchantId', 'Üye İşyeri No (mid)', required: true, path: 'merchant.id'),
                new Field('terminalId', 'Terminal No (tid)', required: true, path: 'terminal.id'),
                new Field('posnetId', 'PosNet ID', required: true, path: 'posnet.id'),
                new Field('encKey', 'Şifreleme Anahtarı (encKey)', required: true, secret: true, path: 'encryption.key'),
                new Field('allowHalf3D', 'Yarım 3D (mdStatus 2,3,4) Kabulü', required: false, type: 'bool', default: false, path: 'secure.partial'),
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
            return $this->direct($request);
        }

        if ($request->redirect === null || $request->redirect === '') {
            throw new Config('PosNet 3D ödeme için returnUrl zorunludur.');
        }

        if ($request->card === null) {
            throw new Config('PosNet 3D ödeme için kart bilgisi zorunludur.');
        }

        $xid = self::xid($request->order);
        $currency = self::currency($request->amount->currency);

        $payload = [
            'mid' => $this->merchant,
            'tid' => $this->terminal,
            'oosRequestData' => [
                'posnetid' => $this->posnet,
                'ccno' => $request->card->number,
                'expDate' => $request->card->yy() . $request->card->mm(),
                'cvc' => $request->card->cvv,
                'amount' => (string) $request->amount->amount,
                'currencyCode' => $currency,
                'installment' => self::installment($request->installments),
                'XID' => $xid,
                'cardHolderName' => $request->card->holder,
                'tranType' => $request->capture ? 'Sale' : 'Auth',
            ],
        ];

        $dom = $this->xml($payload, $request->order, $request->amount);
        if ($dom instanceof Result) {
            return $dom;
        }

        $approved = trim((string) Xml::text($dom, 'approved'));
        if ($approved !== '1') {
            return $this->failure($dom, $request->order, $request->amount);
        }

        $data1 = trim((string) Xml::text($dom, 'data1'));
        $data2 = trim((string) Xml::text($dom, 'data2'));
        $sign = trim((string) Xml::text($dom, 'sign'));

        if ($data1 === '' || $sign === '') {
            return new Result(
                status: Status::UNKNOWN,
                order: $request->order,
                amount: $request->amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'PosNet OOS yanıtı eksik.'),
            );
        }

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: $request->capture,
            context: [
                'xid' => $xid,
                'currency' => $currency,
            ],
        );

        return new Result(
            status: Status::ACTION,
            order: $request->order,
            amount: $request->amount,
            pending: $pending,
            action: Action::post($this->secure, [
                'mid' => $this->merchant,
                'posnetID' => $this->posnet,
                'posnetData' => $data1,
                'posnetData2' => $data2,
                'digest' => $sign,
                'merchantReturnURL' => $request->redirect,
                'url' => '',
                'lang' => strtolower($request->locale) === 'en' ? 'en' : 'tr',
            ]),
        );
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     */
    public function complete(Pending $pending, array $callback): Result
    {
        $packet = self::field($callback, 'BankPacket');
        $envelope = self::field($callback, 'MerchantPacket');
        $sign = self::field($callback, 'Sign');

        if ($packet === '' || $envelope === '' || $sign === '') {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'MISSING_PACKETS',
                    detail: 'PosNet 3D callback paketleri eksik.',
                ),
            );
        }

        $xid = isset($pending->context['xid']) && is_string($pending->context['xid'])
            ? $pending->context['xid']
            : self::xid($pending->order);
        $currency = $pending->context['currency'] ?? $pending->context['currencyCode'] ?? null;
        $currency = is_string($currency) ? $currency : self::currency($pending->amount->currency);
        $minor = (string) $pending->amount->amount;

        $mac = Signer::requestMac(
            xid: $xid,
            amount: $minor,
            currencyCode: $currency,
            merchantId: $this->merchant,
            terminalId: $this->terminal,
            encKey: $this->key,
        );

        // 1. Adım: oosResolveMerchantData ile 3D yanıtını çöz ve doğrula
        $resolution = $this->xml([
            'mid' => $this->merchant,
            'tid' => $this->terminal,
            'oosResolveMerchantData' => [
                'bankData' => $packet,
                'merchantData' => $envelope,
                'sign' => $sign,
                'mac' => $mac,
            ],
        ], $pending->order, $pending->amount);

        if ($resolution instanceof Result) {
            return $resolution;
        }

        if (trim((string) Xml::text($resolution, 'approved')) !== '1') {
            return $this->failure($resolution, $pending->order, $pending->amount);
        }

        $identifier = trim((string) Xml::text($resolution, 'xid'));
        $amount = trim((string) Xml::text($resolution, 'amount'));
        $iso = trim((string) Xml::text($resolution, 'currency'));
        $authentication = trim((string) Xml::text($resolution, 'mdStatus'));
        $proof = trim((string) Xml::text($resolution, 'mac'));

        $valid = Signer::verifyResolveMac(
            mdStatus: $authentication,
            xid: $identifier,
            amount: $amount,
            currencyCode: $iso,
            merchantId: $this->merchant,
            terminalId: $this->terminal,
            encKey: $this->key,
            receivedMac: $proof,
        );

        if (!$valid || $identifier !== $xid || $amount !== $minor || $iso !== $currency) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'MAC_OR_PAYLOAD_MISMATCH',
                    detail: 'PosNet 3D çözümleme MAC veya sipariş/tutar doğrulaması başarısız.',
                ),
            );
        }

        if (!$this->accepted($authentication)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication !== '' ? $authentication : null,
                    detail: trim((string) Xml::text($resolution, 'mdErrorMessage')) ?: 'PosNet 3D doğrulaması başarısız.',
                ),
            );
        }

        // 2. Adım: oosTranData ile finansallaştırma (provizyon)
        $transaction = $this->xml([
            'mid' => $this->merchant,
            'tid' => $this->terminal,
            'oosTranData' => [
                'bankData' => $packet,
                'merchantData' => $envelope,
                'sign' => $sign,
                'wpAmount' => '0',
                'mac' => $mac,
            ],
        ], $pending->order, $pending->amount);

        if ($transaction instanceof Result) {
            return $transaction;
        }

        return $this->transaction(
            $transaction,
            $pending->order,
            $pending->amount,
            $pending->capture ? Status::PAID : Status::AUTHORIZED,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $dom = $this->xml([
            'mid' => $this->merchant,
            'tid' => $this->terminal,
            'agreement' => [
                'orderID' => 'TDSC_' . self::xid($orderId),
            ],
        ], $orderId);

        if ($dom instanceof Result) {
            return $dom;
        }

        if (trim((string) Xml::text($dom, 'approved')) !== '1') {
            return $this->failure($dom, $orderId, null);
        }

        $state = strtoupper(trim((string) Xml::text($dom, 'state')));
        $status = match ($state) {
            'SALE', 'CAPT' => Status::PAID,
            'AUTH' => Status::AUTHORIZED,
            'REVERSE', 'VOID' => Status::CANCELLED,
            'RETURN' => Status::REFUNDED,
            default => Status::UNKNOWN,
        };

        $log = trim((string) Xml::text($dom, 'hostLogKey'));
        $authorization = trim((string) Xml::text($dom, 'authCode'));

        return new Result(
            status: $status,
            order: $orderId,
            transaction: $log !== '' ? $log : null,
            auth: $authorization !== '' ? $authorization : null,
            reference: $log !== '' ? $log : null,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $reverse = ['transaction' => 'sale'];
        if ($reference !== null && trim($reference) !== '') {
            $reverse['hostLogKey'] = trim($reference);
        } else {
            $reverse['orderID'] = 'TDSC_' . self::xid($orderId);
        }

        $dom = $this->xml([
            'mid' => $this->merchant,
            'tid' => $this->terminal,
            'tranDateRequired' => '1',
            'reverse' => $reverse,
        ], $orderId, $amount);

        if ($dom instanceof Result) {
            return $dom;
        }

        return $this->transaction($dom, $orderId, $amount, Status::CANCELLED);
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $return = [
            'amount' => (string) $amount->amount,
            'currencyCode' => self::currency($amount->currency),
        ];

        if ($reference !== null && trim($reference) !== '') {
            $return['hostLogKey'] = trim($reference);
        } else {
            $return['orderID'] = 'TDSC_' . self::xid($orderId);
        }

        $dom = $this->xml([
            'mid' => $this->merchant,
            'tid' => $this->terminal,
            'tranDateRequired' => '1',
            'return' => $return,
        ], $orderId, $amount);

        if ($dom instanceof Result) {
            return $dom;
        }

        return $this->transaction($dom, $orderId, $amount, Status::REFUNDED);
    }

    /**
     * Collect all or part of an authorized amount.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($reference === null || trim($reference) === '') {
            throw new Config('PosNet kapama (capt) işlemi için hostLogKey (reference) zorunludur.');
        }

        if ($amount === null) {
            throw new Config('PosNet kapama (capt) işlemi için tutar zorunludur.');
        }

        $dom = $this->xml([
            'mid' => $this->merchant,
            'tid' => $this->terminal,
            'tranDateRequired' => '1',
            'capt' => [
                'hostLogKey' => trim($reference),
                'amount' => (string) $amount->amount,
                'currencyCode' => self::currency($amount->currency),
                'installment' => '00',
            ],
        ], $orderId, $amount);

        if ($dom instanceof Result) {
            return $dom;
        }

        return $this->transaction($dom, $orderId, $amount, Status::PAID);
    }

    /**
     * Submit a payment without a 3D Secure challenge.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    private function direct(Request $request): Result
    {
        if ($request->card === null) {
            throw new Config('PosNet Non-3D ödeme için kart bilgisi zorunludur.');
        }

        $tag = $request->capture ? 'sale' : 'auth';
        $dom = $this->xml([
            'mid' => $this->merchant,
            'tid' => $this->terminal,
            'tranDateRequired' => '1',
            $tag => [
                'orderID' => self::xid($request->order),
                'installment' => self::installment($request->installments),
                'amount' => (string) $request->amount->amount,
                'currencyCode' => self::currency($request->amount->currency),
                'ccno' => $request->card->number,
                'expDate' => $request->card->yy() . $request->card->mm(),
                'cvc' => $request->card->cvv,
            ],
        ], $request->order, $request->amount);

        if ($dom instanceof Result) {
            return $dom;
        }

        return $this->transaction(
            $dom,
            $request->order,
            $request->amount,
            $request->capture ? Status::PAID : Status::AUTHORIZED,
        );
    }

    /** Map an XML transaction to a payment result. */
    private function transaction(
        DOMDocument $dom,
        string $order,
        ?Money $amount,
        Status $success,
    ): Result {
        $approved = trim((string) Xml::text($dom, 'approved'));
        if ($approved === '1') {
            $log = trim((string) Xml::text($dom, 'hostlogkey')) ?: trim((string) Xml::text($dom, 'hostLogKey'));
            $authorization = trim((string) Xml::text($dom, 'authCode'));

            return new Result(
                status: $success,
                order: $order,
                amount: $amount,
                transaction: $log !== '' ? $log : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $log !== '' ? $log : null,
            );
        }

        return $this->failure($dom, $order, $amount);
    }

    /** Translate a failed operation into a payment result. */
    private function failure(DOMDocument $dom, string $order, ?Money $amount): Result
    {
        $approved = trim((string) Xml::text($dom, 'approved'));
        $code = trim((string) Xml::text($dom, 'respCode'));
        $text = trim((string) Xml::text($dom, 'respText'));

        if ($approved === '' && $code === '') {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan PosNet yanıtı.'),
            );
        }

        $error = Codes::map($code !== '' ? $code : null, $text !== '' ? $text : null);

        return new Result(
            status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
            order: $order,
            amount: $amount,
            error: $error,
        );
    }

    /**
     * Submit an XML request and parse the response.
     *
     * @param array<string, mixed> $payload
     */
    private function xml(array $payload, string $order, ?Money $amount = null): DOMDocument|Result
    {
        $xml = Xml::build('posnetRequest', $payload);

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
                body: 'xmldata=' . rawurlencode($xml),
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
                    detail: 'PosNet XML yanıtı ayrıştırılamadı.',
                ),
            );
        }

        return $dom;
    }

    /** Check whether the authentication status meets the configured policy. */
    private function accepted(string $authentication): bool
    {
        if ($authentication === '1') {
            return true;
        }

        return $this->partial && in_array($authentication, ['2', '3', '4'], true);
    }

    /** Format an order identifier for the 3D Secure exchange. */
    private static function xid(string $order): string
    {
        $cleaned = preg_replace('/[^A-Za-z0-9]/', '', $order) ?? $order;
        if (strlen($cleaned) >= 20) {
            return substr($cleaned, 0, 20);
        }

        return str_pad($cleaned, 20, '0', STR_PAD_LEFT);
    }

    /** Format the installment count for the provider. */
    private static function installment(int $installments): string
    {
        if ($installments <= 1) {
            return '00';
        }

        return str_pad((string) $installments, 2, '0', STR_PAD_LEFT);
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
