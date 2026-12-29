<?php

declare(strict_types=1);

namespace Vpos\Driver\Param;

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
 * Processes payments through Param.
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
    private const string SOAP = 'https://turkpos.com.tr/';

    private readonly string $client;
    private readonly string $username;
    private readonly string $password;
    private readonly string $guid;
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
        $this->client = $settings->string('client.code');
        $this->username = $settings->string('client.username');
        $this->password = $settings->string('client.password');
        $this->guid = $settings->string('guid');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = $endpoints->require('api');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'param',
            fields: [
                new Field('clientCode', 'CLIENT_CODE (Üye İşyeri Kodu)', required: true, path: 'client.code'),
                new Field('clientUsername', 'CLIENT_USERNAME', required: true, path: 'client.username'),
                new Field('clientPassword', 'CLIENT_PASSWORD', required: true, secret: true, path: 'client.password'),
                new Field('guid', 'GUID (Üye İşyeri Anahtarı)', required: true, secret: true),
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
        if ($request->card === null) {
            throw new Config('Param ödeme için kart bilgisi zorunludur.');
        }

        if ($request->secure && ($request->redirect === null || $request->redirect === '')) {
            throw new Config('Param 3D ödeme için returnUrl zorunludur.');
        }

        $decimal = str_replace('.', ',', $request->amount->format());
        $installment = $request->installments > 1 ? (string) $request->installments : '1';
        $success = $request->redirect ?? '';
        $failure = $request->cancel ?? $success;
        $foreign = $request->amount->currency !== Currency::TRY;
        $preauthorization = !$request->capture;

        if ($foreign) {
            $action = 'TP_Islem_Odeme_WD';
            $hash = Signer::requestHash([
                $this->client,
                $this->guid,
                $decimal,
                $decimal,
                $request->order,
                $failure,
                $success,
            ]);
        } elseif ($preauthorization) {
            $action = 'TP_Islem_Odeme_OnProv_WMD';
            $hash = Signer::requestHash([
                $this->client,
                $this->guid,
                $decimal,
                $decimal,
                $request->order,
                $failure,
                $success,
            ]);
        } else {
            $action = 'TP_WMD_UCD';
            $hash = Signer::requestHash([
                $this->client,
                $this->guid,
                $installment,
                $decimal,
                $decimal,
                $request->order,
            ]);
        }

        $parameters = [
            'GUID' => $this->guid,
            'KK_Sahibi' => $request->card->holder,
            'KK_No' => $request->card->number,
            'KK_SK_Ay' => $request->card->mm(),
            'KK_SK_Yil' => (string) $request->card->year,
            'KK_CVC' => $request->card->cvv,
            'KK_Sahibi_GSM' => $request->phone ?? '',
            'Hata_URL' => $failure,
            'Basarili_URL' => $success,
            'Siparis_ID' => $request->order,
            'Islem_Tutar' => $decimal,
            'Toplam_Tutar' => $decimal,
            'Islem_Hash' => $hash,
            'Islem_Guvenlik_Tip' => $request->secure ? '3D' : 'NS',
            'Islem_ID' => $request->order,
            'IPAdr' => $request->ip ?? '127.0.0.1',
        ];

        if (!$foreign && !$preauthorization) {
            $parameters['Taksit'] = $installment;
        }

        if ($foreign) {
            $parameters['Doviz_Kodu'] = self::currency($request->amount->currency);
        }

        $res = $this->soap($action, $parameters, $request->order, $request->amount);
        if ($res instanceof Result) {
            return $res;
        }

        $sonuc = (int) ($res['Sonuc'] ?? -1);
        $result = $res['Sonuc_Str'] ?? '';
        $html = $res['UCD_HTML'] ?? '';
        $transaction = $res['Islem_ID'] ?? '';

        if (!$request->secure) {
            if ($sonuc > 0 && $html === 'NONSECURE' && (int) $transaction > 0) {
                return new Result(
                    status: $request->capture ? Status::PAID : Status::AUTHORIZED,
                    order: $request->order,
                    amount: $request->amount,
                    transaction: $transaction,
                    raw: $res,
                );
            }

            $bank = ($res['Banka_Sonuc_Kod'] ?? '') !== '' ? $res['Banka_Sonuc_Kod'] : (string) $sonuc;

            return new Result(
                status: Status::DECLINED,
                order: $request->order,
                amount: $request->amount,
                error: Codes::map($bank, $result !== '' ? $result : null),
                raw: $res,
            );
        }

        if ($sonuc > 0 && $html !== '' && $html !== 'NONSECURE') {
            $pending = new Pending(
                provider: $this->provider,
                order: $request->order,
                amount: $request->amount,
                capture: $request->capture,
                reference: $transaction !== '' ? $transaction : null,
            );

            return new Result(
                status: Status::ACTION,
                order: $request->order,
                amount: $request->amount,
                pending: $pending,
                action: Action::html($html),
                raw: $res,
            );
        }

        $bank = ($res['Banka_Sonuc_Kod'] ?? '') !== '' ? $res['Banka_Sonuc_Kod'] : (string) $sonuc;

        return new Result(
            status: Status::DECLINED,
            order: $request->order,
            amount: $request->amount,
            error: Codes::map($bank, $result !== '' ? $result : null),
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
        if (!Signer::verify3DCallback($callback, $this->guid)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'HASH_MISMATCH',
                    detail: 'Param 3D islemHash doğrulaması başarısız.',
                ),
            );
        }

        $order = self::text($callback, 'orderId');
        if ($order !== $pending->order) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'ORDER_MISMATCH',
                    detail: 'Param 3D sipariş numarası uyuşmuyor.',
                ),
            );
        }

        $received = self::text($callback, 'amount');
        $expected = str_replace('.', ',', $pending->amount->format());
        if ($received !== '' && $received !== $expected && $received !== $pending->amount->format()) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'AMOUNT_MISMATCH',
                    detail: 'Param 3D tutar uyuşmuyor.',
                ),
            );
        }

        $authentication = self::text($callback, 'mdStatus');
        if (!in_array($authentication, ['1', '2', '3', '4'], true)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication !== '' ? $authentication : 'MD_STATUS_FAIL',
                    detail: 'Param 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $res = $this->soap('TP_WMD_Pay', [
            'GUID' => $this->guid,
            'UCD_MD' => self::text($callback, 'md'),
            'Islem_GUID' => self::text($callback, 'islemGUID'),
            'Siparis_ID' => $pending->order,
        ], $pending->order, $pending->amount);

        if ($res instanceof Result) {
            return $res;
        }

        $sonuc = (int) ($res['Sonuc'] ?? -1);
        $receipt = $res['Dekont_ID'] ?? '';
        $message = $res['Sonuc_Ack'] ?? ($res['Sonuc_Str'] ?? '');

        if ($sonuc > 0 && (int) $receipt > 0) {
            return new Result(
                status: $pending->capture ? Status::PAID : Status::AUTHORIZED,
                order: $pending->order,
                amount: $pending->amount,
                transaction: $receipt,
                auth: ($res['Bank_AuthCode'] ?? '') !== '' ? $res['Bank_AuthCode'] : null,
                raw: $res,
            );
        }

        $bank = ($res['Banka_Sonuc_Kod'] ?? '') !== '' ? $res['Banka_Sonuc_Kod'] : (string) $sonuc;

        return new Result(
            status: Status::DECLINED,
            order: $pending->order,
            amount: $pending->amount,
            error: Codes::map($bank, $message !== '' ? $message : null),
            raw: $res,
        );
    }

    /**
     * Collect all or part of an authorized amount.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if ($amount === null) {
            throw new Config('Param ön provizyon kapama için tutar zorunludur.');
        }

        $res = $this->soap('TP_Islem_Odeme_OnProv_Kapa', [
            'GUID' => $this->guid,
            'Prov_ID' => $reference ?? '',
            'Prov_Tutar' => str_replace('.', ',', $amount->format()),
            'Siparis_ID' => $orderId,
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        $sonuc = (int) ($res['Sonuc'] ?? -1);
        if ($sonuc > 0) {
            return new Result(
                status: Status::PAID,
                order: $orderId,
                amount: $amount,
                transaction: ($res['Dekont_ID'] ?? '') !== '' ? $res['Dekont_ID'] : null,
                raw: $res,
            );
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map((string) $sonuc, ($res['Sonuc_Str'] ?? '') !== '' ? $res['Sonuc_Str'] : null),
            raw: $res,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $res = $this->soap('TP_Islem_Iptal_Iade_Kismi2', [
            'GUID' => $this->guid,
            'Durum' => 'IPTAL',
            'Siparis_ID' => $orderId,
            'Tutar' => $amount !== null ? $amount->format() : '0.00',
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        $sonuc = (int) ($res['Sonuc'] ?? -1);
        if ($sonuc > 0) {
            return new Result(status: Status::CANCELLED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map((string) $sonuc, ($res['Sonuc_Str'] ?? '') !== '' ? $res['Sonuc_Str'] : null),
            raw: $res,
        );
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $res = $this->soap('TP_Islem_Iptal_Iade_Kismi2', [
            'GUID' => $this->guid,
            'Durum' => 'IADE',
            'Siparis_ID' => $orderId,
            'Tutar' => $amount->format(),
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        $sonuc = (int) ($res['Sonuc'] ?? -1);
        if ($sonuc > 0) {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map((string) $sonuc, ($res['Sonuc_Str'] ?? '') !== '' ? $res['Sonuc_Str'] : null),
            raw: $res,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $res = $this->soap('TP_Islem_Sorgulama4', [
            'GUID' => $this->guid,
            'Siparis_ID' => $orderId,
        ], $orderId);

        if ($res instanceof Result) {
            return $res;
        }

        $sonuc = (int) ($res['Sonuc'] ?? -1);
        $durum = strtoupper($res['Durum'] ?? '');
        if ($sonuc > 0 && ($durum === 'OK' || $durum === 'BASARILI' || (int) ($res['Dekont_ID'] ?? 0) > 0)) {
            return new Result(
                status: Status::PAID,
                order: $orderId,
                transaction: ($res['Dekont_ID'] ?? '') !== '' ? $res['Dekont_ID'] : null,
                raw: $res,
            );
        }

        if ($durum === 'IPTAL') {
            return new Result(status: Status::CANCELLED, order: $orderId, raw: $res);
        }

        if ($durum === 'IADE') {
            return new Result(status: Status::REFUNDED, order: $orderId, raw: $res);
        }

        return new Result(
            status: Status::UNKNOWN,
            order: $orderId,
            error: new Error(code: Code::UNMAPPED, remote: (string) $sonuc, detail: $res['Sonuc_Str'] ?? null),
            raw: $res,
        );
    }

    /**
     * Call the provider's SOAP service.
     *
     * @param array<string, string> $params
     * @return array<string, string>|Result
     */
    private function soap(string $action, array $params, string $order, ?Money $amount = null): array|Result
    {
        $fields = '<G>'
            . '<CLIENT_CODE>' . self::escape($this->client) . '</CLIENT_CODE>'
            . '<CLIENT_USERNAME>' . self::escape($this->username) . '</CLIENT_USERNAME>'
            . '<CLIENT_PASSWORD>' . self::escape($this->password) . '</CLIENT_PASSWORD>'
            . '</G>';

        foreach ($params as $key => $value) {
            $fields .= '<' . $key . '>' . self::escape($value) . '</' . $key . '>';
        }

        $xml = '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"'
            . ' xmlns:xsd="http://www.w3.org/2001/XMLSchema"'
            . ' xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            . '<soap:Body>'
            . '<' . $action . ' xmlns="' . self::SOAP . '">' . $fields . '</' . $action . '>'
            . '</soap:Body></soap:Envelope>';

        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api,
                headers: [
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'SOAPAction' => '"' . self::SOAP . $action . '"',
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Param SOAP yanıtı ayrıştırılamadı.'),
            );
        }

        $nodes = $dom->getElementsByTagName($action . 'Result');
        $target = $nodes->length > 0 ? $nodes->item(0) : $dom->documentElement;
        if ($target === null) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Param SOAP sonucu bulunamadı.'),
            );
        }

        $flat = [];
        foreach ($target->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $flat[$child->localName] = trim($child->textContent);
            }
        }

        return $flat;
    }

    /**
     * Format the currency for the provider.
     *
     * @throws Config If the currency is unsupported.
     */
    private static function currency(Currency $currency): string
    {
        return match ($currency) {
            Currency::TRY => '1000',
            Currency::USD => '1001',
            Currency::EUR => '1002',
            Currency::GBP => '1003',
            default => throw new Config(sprintf('Param para birimini desteklemiyor: "%s".', $currency->value)),
        };
    }

    /** Escape text for inclusion in an XML request. */
    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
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
