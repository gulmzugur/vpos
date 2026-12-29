<?php

declare(strict_types=1);

namespace Vpos\Driver\Paynkolay;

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
use Vpos\Payment\Installment;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;

/**
 * Processes payments through Paynkolay.
 *
 * @phpstan-import-type Settings from Provider
 */
final class Driver implements
    Contract\Driver,
    Contract\Payment\Complete,
    Contract\Payment\Query,
    Contract\Payment\Cancel,
    Contract\Payment\Refund,
    Contract\Card\Installment
{
    private readonly string $sx;
    private readonly string $secret;
    private readonly string $cancel;
    private readonly string $list;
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
        $this->sx = $settings->string('sx');
        $this->secret = $settings->string('secret.key');
        $this->cancel = $settings->string('cancel.key', $this->sx);
        $this->list = $settings->string('list.key', $this->sx);

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'paynkolay',
            fields: [
                new Field('sx', 'SX (Üye İşyeri Anahtarı)', required: true),
                new Field('secretKey', 'Gizli Anahtar (SecretKey)', required: true, secret: true, path: 'secret.key'),
                new Field('cancelSx', 'İptal/İade SX Anahtarı (farklıysa)', required: false, secret: true, path: 'cancel.key'),
                new Field('listSx', 'Listeleme/Sorgulama SX Anahtarı (farklıysa)', required: false, secret: true, path: 'list.key'),
            ],
            capabilities: [
                Capability::THREEDS,
                Capability::NONSECURE,
                Capability::CANCEL,
                Capability::REFUND,
                Capability::PARTIAL,
                Capability::QUERY,
                Capability::INSTALLMENTS,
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
        if ($request->card === null) {
            throw new Config('Paynkolay ödeme için kart bilgisi zorunludur.');
        }

        if ($request->secure && ($request->redirect === null || $request->redirect === '')) {
            throw new Config('Paynkolay 3D ödeme için returnUrl zorunludur.');
        }

        $decimal = $request->amount->format();
        $rnd = gmdate('d.m.Y H:i:s');
        $success = $request->secure ? (string) $request->redirect : '';
        $failure = $request->secure ? ($request->cancel ?? (string) $request->redirect) : '';
        $customer = '';

        $hash = Signer::hash([
            $this->sx,
            $request->order,
            $decimal,
            $success,
            $failure,
            $rnd,
            $customer,
            $this->secret,
        ]);

        $params = [
            'sx' => $this->sx,
            'clientRefCode' => $request->order,
            'amount' => $decimal,
            'installmentNo' => (string) ($request->installments > 1 ? $request->installments : 1),
            'cardHolderName' => $request->card->holder,
            'month' => (string) $request->card->month,
            'year' => (string) $request->card->year,
            'cvv' => $request->card->cvv,
            'cardNumber' => $request->card->number,
            'transactionType' => 'SALES',
            'rnd' => $rnd,
            'environment' => 'API',
            'currencyNumber' => $request->amount->currency->numeric(),
            'cardHolderIP' => $request->ip ?? '127.0.0.1',
            'successUrl' => $success,
            'failUrl' => $failure,
            'customerKey' => $customer,
            'use3D' => $request->secure ? 'true' : 'false',
            'hashDatav2' => $hash,
        ];

        $res = $this->form('/Vpos/v1/Payment', $params, $request->order, $request->amount);
        if ($res instanceof Result) {
            return $res;
        }

        $code = self::text($res, 'RESPONSE_CODE');
        $use3d = strtolower(self::text($res, 'USE_3D'));

        if ($code === '2') {
            if ($use3d === 'true') {
                $html = self::clean(self::text($res, 'BANK_REQUEST_MESSAGE'));
                if ($html !== '') {
                    $pending = new Pending(
                        provider: $this->provider,
                        order: $request->order,
                        amount: $request->amount,
                        capture: $request->capture,
                        reference: self::text($res, 'REFERENCE_CODE') ?: null,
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
            } else {
                $authorization = self::text($res, 'AUTH_CODE');
                if ($authorization !== '' && $authorization !== '0') {
                    return new Result(
                        status: Status::PAID,
                        order: $request->order,
                        amount: $request->amount,
                        transaction: self::text($res, 'REFERENCE_CODE') ?: null,
                        auth: $authorization,
                        raw: $res,
                    );
                }
            }
        }

        return new Result(
            status: Status::DECLINED,
            order: $request->order,
            amount: $request->amount,
            error: Codes::map(
                self::text($res, 'BANK_RESPONSE_CODE') ?: ($code !== '' ? $code : null),
                self::text($res, 'RESPONSE_DATA') ?: null,
            ),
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
        $order = self::text($callback, 'CLIENT_REFERENCE_CODE');
        $reference = self::text($callback, 'REFERENCE_CODE');
        $received = self::text($callback, 'AMOUNT');

        if (
            $order !== $pending->order
            || ($pending->reference !== null && $reference !== '' && $reference !== $pending->reference)
            || ($received !== '' && $received !== $pending->amount->format())
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'Paynkolay 3D sipariş, referans veya tutar uyuşmuyor.',
                ),
            );
        }

        $signature = self::text($callback, 'hashDatav2');
        if ($signature !== '') {
            if (!Signer::verify($signature, [$this->sx, $order, $reference, $this->secret])) {
                return new Result(
                    status: Status::FAILED,
                    order: $pending->order,
                    amount: $pending->amount,
                    error: new Error(
                        code: Code::SIGNATURE,
                        remote: 'HASH_MISMATCH',
                        detail: 'Paynkolay 3D hash doğrulaması başarısız.',
                    ),
                );
            }
        }

        $authentication = self::text($callback, 'MD_STATUS');
        if ($authentication !== '' && !in_array($authentication, ['1', '2', '3', '4'], true)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication,
                    detail: self::text($callback, 'RESPONSE_DATA') ?: 'Paynkolay 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        if (self::text($callback, 'RESPONSE_CODE') !== '2') {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: self::text($callback, 'RESPONSE_CODE') ?: '3D_FAIL',
                    detail: self::text($callback, 'RESPONSE_DATA') ?: 'Paynkolay 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        $res = $this->form('/Vpos/v1/CompletePayment', [
            'sx' => $this->sx,
            'referenceCode' => $reference,
        ], $pending->order, $pending->amount);

        if ($res instanceof Result) {
            return $res;
        }

        $code = self::text($res, 'RESPONSE_CODE');
        $authorization = self::text($res, 'AUTH_CODE');
        $amount = self::text($res, 'AMOUNT');

        if ($amount !== '' && $amount !== $pending->amount->format()) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'AMOUNT_MISMATCH',
                    detail: 'Paynkolay tamamlama yanıtındaki tutar uyuşmuyor.',
                ),
                raw: $res,
            );
        }

        if ($code === '2' && $authorization !== '' && $authorization !== '0') {
            return new Result(
                status: Status::PAID,
                order: $pending->order,
                amount: $pending->amount,
                transaction: self::text($res, 'REFERENCE_CODE') ?: ($reference !== '' ? $reference : null),
                auth: $authorization,
                raw: $res,
            );
        }

        return new Result(
            status: Status::DECLINED,
            order: $pending->order,
            amount: $pending->amount,
            error: Codes::map(
                self::text($res, 'BANK_RESPONSE_CODE') ?: ($code !== '' ? $code : null),
                self::text($res, 'RESPONSE_DATA') ?: null,
            ),
            raw: $res,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $ref = $reference ?? $orderId;
        $hash = Signer::hash([$this->cancel, $ref, 'cancel', '', '', $this->secret]);

        $res = $this->form('/Vpos/v1/CancelRefundPayment', [
            'sx' => $this->cancel,
            'referenceCode' => $ref,
            'type' => 'cancel',
            'amount' => '',
            'trxDate' => '',
            'hashDatav2' => $hash,
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        if (self::text($res, 'RESPONSE_CODE') === '2') {
            return new Result(status: Status::CANCELLED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($res, 'RESPONSE_CODE') ?: null, self::text($res, 'RESPONSE_DATA') ?: null),
            raw: $res,
        );
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $ref = $reference ?? $orderId;
        $decimal = $amount->format();
        $hash = Signer::hash([$this->cancel, $ref, 'refund', $decimal, '', $this->secret]);

        $res = $this->form('/Vpos/v1/CancelRefundPayment', [
            'sx' => $this->cancel,
            'referenceCode' => $ref,
            'type' => 'refund',
            'amount' => $decimal,
            'trxDate' => '',
            'hashDatav2' => $hash,
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        if (self::text($res, 'RESPONSE_CODE') === '2') {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map(self::text($res, 'RESPONSE_CODE') ?: null, self::text($res, 'RESPONSE_DATA') ?: null),
            raw: $res,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $end = gmdate('d.m.Y');
        $start = gmdate('d.m.Y', time() - (29 * 86400));

        $hash = Signer::hash([
            $this->list,
            $start,
            $end,
            $orderId,
            $this->secret,
        ]);

        $res = $this->form('/Vpos/Payment/PaymentList', [
            'sx' => $this->list,
            'startDate' => $start,
            'endDate' => $end,
            'clientRefCode' => $orderId,
            'hashDatav2' => $hash,
        ], $orderId);

        if ($res instanceof Result) {
            return $res;
        }

        $code = self::text($res, 'RESPONSE_CODE');
        if ($code !== '2') {
            if ($code !== '') {
                $error = Codes::map($code, self::text($res, 'RESPONSE_DATA') ?: null);

                return new Result(
                    status: $error->code === Code::CONFIG ? Status::FAILED : Status::DECLINED,
                    order: $orderId,
                    error: $error,
                    raw: $res,
                );
            }

            return new Result(
                status: Status::UNKNOWN,
                order: $orderId,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan Paynkolay sorgu yanıtı.'),
                raw: $res,
            );
        }

        $list = isset($res['LIST']) && is_array($res['LIST']) ? $res['LIST'] : [];
        if ($list === []) {
            return new Result(
                status: Status::PENDING,
                order: $orderId,
                raw: $res,
            );
        }

        /** @var array<string, mixed>|null $selected */
        $selected = null;
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            /** @var array<string, mixed> $item */
            $selected = $item;
            $state = strtoupper(self::text($item, 'STATUS'));
            $type = strtoupper(self::text($item, 'TRANSACTION_TYPE'));
            if ($state === 'SUCCESS' && ($type === 'CANCEL' || $type === 'REFUND')) {
                break;
            }
        }

        if ($selected === null) {
            return new Result(
                status: Status::PENDING,
                order: $orderId,
                raw: $res,
            );
        }

        $state = strtoupper(self::text($selected, 'STATUS'));
        $type = strtoupper(self::text($selected, 'TRANSACTION_TYPE'));
        $reference = self::text($selected, 'REFERENCE_CODE');
        $authorization = self::text($selected, 'AUTH_CODE');

        if ($state === 'SUCCESS') {
            $status = match ($type) {
                'CANCEL' => Status::CANCELLED,
                'REFUND' => Status::REFUNDED,
                default => Status::PAID,
            };

            return new Result(
                status: $status,
                order: $orderId,
                transaction: $reference !== '' ? $reference : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $reference !== '' ? $reference : null,
                raw: $res,
            );
        }

        if ($state === 'NEW') {
            return new Result(
                status: Status::PENDING,
                order: $orderId,
                transaction: $reference !== '' ? $reference : null,
                reference: $reference !== '' ? $reference : null,
                raw: $res,
            );
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            transaction: $reference !== '' ? $reference : null,
            error: Codes::map(self::text($res, 'ERROR_CODE') ?: '0', self::text($res, 'ERROR_MESSAGE') ?: self::text($res, 'RESPONSE_DATA') ?: null),
            raw: $res,
        );
    }

    /**
     * List available installment plans for the BIN and amount.
     *
     * @return list<\Vpos\Payment\Installment>
     */
    public function installments(string $bin, Money $amount): array
    {
        $clean = substr(preg_replace('/\D/', '', $bin) ?? '', 0, 8);
        $res = $this->form('/Vpos/Payment/PaymentInstallments', [
            'sx' => $this->sx,
            'amount' => $amount->format(),
            'cardNumber' => $clean,
            'iscardvalid' => 'false',
        ], 'inst-' . $clean, $amount);

        if ($res instanceof Result || self::text($res, 'RESPONSE_CODE') !== '2') {
            return [];
        }

        $list = isset($res['PAYMENT_BANK_LIST']) && is_array($res['PAYMENT_BANK_LIST']) ? $res['PAYMENT_BANK_LIST'] : [];
        $options = [];

        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            /** @var array<string, mixed> $item */
            $count = (int) self::text($item, 'INSTALLMENT');
            if ($count < 1) {
                continue;
            }

            $percent = str_replace(',', '.', self::text($item, 'MERCHANT_COMMISSION_RATE'));
            $rate = self::rate($percent);
            $minor = $rate > 0
                ? $amount->amount + intdiv($amount->amount * $rate + 5000, 10000)
                : $amount->amount;
            $total = new Money($minor, $amount->currency);
            $each = new Money(intdiv($minor + $count - 1, $count), $amount->currency);

            $options[] = new Installment(
                count: $count,
                total: $total,
                each: $each,
                program: self::text($item, 'PROGRAM') ?: null,
            );
        }

        return $options;
    }

    /**
     * Submit form fields and parse the provider response.
     *
     * @param array<string, string> $params
     * @return array<string, mixed>|Result
     */
    private function form(string $path, array $params, string $order, ?Money $amount = null): array|Result
    {
        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . $path,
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Paynkolay JSON yanıtı ayrıştırılamadı.'),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Paynkolay yanıtı geçersiz.'),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** Convert a percentage to integer basis points. */
    private static function rate(string $percent): int
    {
        if (!preg_match('/^(\d+)(?:\.(\d+))?$/', trim($percent), $m)) {
            return 0;
        }

        $whole = (int) $m[1];
        $frac = isset($m[2]) ? (int) str_pad(substr($m[2], 0, 2), 2, '0') : 0;

        return ($whole * 100) + $frac;
    }

    /** Normalize escaped HTML from the payment response. */
    private static function clean(string $input): string
    {
        return trim(str_replace(['\\r', '\\n', "\r", "\n", '\\"'], ['', '', '', '', '"'], $input));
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
