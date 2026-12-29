<?php

declare(strict_types=1);

namespace Vpos\Driver\Paynet;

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
use Vpos\Payment\Installment;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;

/**
 * Processes payments through Paynet.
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
    private readonly string $secret;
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
        $this->secret = $settings->string('secret.key');

        $endpoints = new Endpoints($definition, $sandbox, $provider);
        $this->api = rtrim($endpoints->require('api'), '/');
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'paynet',
            fields: [
                new Field('secretKey', 'Gizli API Anahtarı (Secret Key)', required: true, secret: true, path: 'secret.key'),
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
            throw new Config('Paynet ödeme için kart bilgisi zorunludur.');
        }

        if ($request->secure && ($request->redirect === null || $request->redirect === '')) {
            throw new Config('Paynet 3D ödeme için returnUrl zorunludur.');
        }

        $host = 'localhost';
        if ($request->redirect !== null && $request->redirect !== '') {
            $domain = parse_url($request->redirect, PHP_URL_HOST);
            if (is_string($domain) && $domain !== '') {
                $host = $domain;
            }
        }

        $installment = $request->installments > 1 ? $request->installments : 1;
        $payload = [
            'amount' => str_replace('.', ',', $request->amount->format()),
            'reference_no' => $request->order,
            'domain' => $host,
            'card_holder' => $request->card->holder,
            'pan' => $request->card->number,
            'month' => $request->card->month,
            'year' => $request->card->year,
            'cvc' => $request->card->cvv,
            'card_holder_phone' => $request->phone ?? '',
            'card_holder_mail' => $request->email ?? '',
            'instalment' => $installment,
            'add_commission' => $installment > 1,
            'transaction_type' => 1,
        ];

        if ($request->secure) {
            $payload['return_url'] = (string) $request->redirect;
            $res = $this->json('/v2/transaction/tds_initial', $payload, $request->order, $request->amount);
            if ($res instanceof Result) {
                return $res;
            }

            $code = (int) self::text($res, 'code');
            $html = self::text($res, 'html_content');
            if (($code === 0 || $code === 100) && $html !== '') {
                $pending = new Pending(
                    provider: $this->provider,
                    order: $request->order,
                    amount: $request->amount,
                    capture: $request->capture,
                    reference: self::text($res, 'session_id') ?: null,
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

            return new Result(
                status: Status::DECLINED,
                order: $request->order,
                amount: $request->amount,
                error: Codes::map(self::text($res, 'code') ?: null, self::text($res, 'message') ?: null),
                raw: $res,
            );
        }

        $res = $this->json('/v2/transaction/payment', $payload, $request->order, $request->amount);
        if ($res instanceof Result) {
            return $res;
        }

        if (($res['is_succeed'] ?? false) === true) {
            return new Result(
                status: Status::PAID,
                order: $request->order,
                amount: $request->amount,
                transaction: self::text($res, 'xact_id') ?: null,
                auth: self::text($res, 'authorization_code') ?: null,
                raw: $res,
            );
        }

        return new Result(
            status: Status::DECLINED,
            order: $request->order,
            amount: $request->amount,
            error: Codes::map(
                self::text($res, 'bank_error_code') ?: (self::text($res, 'paynet_error_id') ?: null),
                self::text($res, 'paynet_error_message') ?: (self::text($res, 'message') ?: null),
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
        $session = self::text($callback, 'session_id');
        $token = self::text($callback, 'token_id');

        if ($pending->reference !== null && $pending->reference !== '' && $session !== $pending->reference) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'SESSION_MISMATCH',
                    detail: 'Paynet 3D session_id uyuşmuyor.',
                ),
            );
        }

        $authentication = self::text($callback, 'md_status');
        if ($authentication !== '' && !in_array($authentication, ['1', '2', '3', '4'], true)) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: $authentication,
                    detail: self::text($callback, 'message') ?: 'Paynet 3D doğrulaması başarısız.',
                ),
                raw: $callback,
            );
        }

        if ($session === '' || $token === '') {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::THREEDS,
                    remote: 'MISSING_SESSION',
                    detail: self::text($callback, 'paynet_error_message') ?: (self::text($callback, 'message') ?: 'Paynet 3D oturum bilgisi eksik.'),
                ),
                raw: $callback,
            );
        }

        $res = $this->json('/v2/transaction/tds_charge', [
            'session_id' => $session,
            'token_id' => $token,
            'transaction_type' => 1,
        ], $pending->order, $pending->amount);

        if ($res instanceof Result) {
            return $res;
        }

        $reference = self::text($res, 'reference_no');
        $amount = self::text($res, 'amount');
        $expected = str_replace('.', ',', $pending->amount->format());

        if (
            ($reference !== '' && $reference !== $pending->order)
            || ($amount !== '' && $amount !== $pending->amount->format() && $amount !== $expected)
        ) {
            return new Result(
                status: Status::FAILED,
                order: $pending->order,
                amount: $pending->amount,
                error: new Error(
                    code: Code::SIGNATURE,
                    remote: 'PAYLOAD_MISMATCH',
                    detail: 'Paynet tahsilat yanıtındaki sipariş veya tutar uyuşmuyor.',
                ),
                raw: $res,
            );
        }

        if (($res['is_succeed'] ?? false) === true) {
            return new Result(
                status: Status::PAID,
                order: $pending->order,
                amount: $pending->amount,
                transaction: self::text($res, 'xact_id') ?: null,
                auth: self::text($res, 'authorization_code') ?: null,
                raw: $res,
            );
        }

        return new Result(
            status: Status::DECLINED,
            order: $pending->order,
            amount: $pending->amount,
            error: Codes::map(
                self::text($res, 'bank_error_code') ?: (self::text($res, 'paynet_error_id') ?: null),
                self::text($res, 'paynet_error_message') ?: (self::text($res, 'message') ?: null),
            ),
            raw: $res,
        );
    }

    /** Void the original transaction. */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        $res = $this->json('/v1/transaction/reversed_request', [
            'xact_id' => $reference ?? $orderId,
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        $code = self::text($res, 'code');
        if ($code === '0' || $code === '100') {
            return new Result(status: Status::CANCELLED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map($code !== '' ? $code : null, self::text($res, 'message') ?: null),
            raw: $res,
        );
    }

    /** Return the requested amount to the payer. */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        $res = $this->json('/v1/transaction/reversed_request', [
            'xact_id' => $reference ?? $orderId,
            'amount' => (string) $amount->amount,
        ], $orderId, $amount);

        if ($res instanceof Result) {
            return $res;
        }

        $code = self::text($res, 'code');
        if ($code === '0' || $code === '100') {
            return new Result(status: Status::REFUNDED, order: $orderId, amount: $amount, raw: $res);
        }

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            amount: $amount,
            error: Codes::map($code !== '' ? $code : null, self::text($res, 'message') ?: null),
            raw: $res,
        );
    }

    /** Look up the provider's current status for an order. */
    public function query(string $orderId): Result
    {
        $res = $this->json('/v1/transaction/detail', [
            'reference_no' => $orderId,
        ], $orderId);

        if ($res instanceof Result) {
            return $res;
        }

        $code = self::text($res, 'code');
        if ($code !== '0' && $code !== '100') {
            if ($code !== '') {
                $error = Codes::map($code, self::text($res, 'message') ?: null);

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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Tanınmayan Paynet sorgu yanıtı.'),
                raw: $res,
            );
        }

        $rows = [];
        if (isset($res['Data']) && is_array($res['Data'])) {
            $rows = $res['Data'];
        } elseif (isset($res['data']) && is_array($res['data'])) {
            $rows = $res['data'];
        }

        /** @var array<string, mixed>|null $tx */
        $tx = null;
        foreach ($rows as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $tx = $row;
                break;
            }
        }

        if ($tx === null) {
            return new Result(
                status: Status::PENDING,
                order: $orderId,
                raw: $res,
            );
        }

        $transaction = self::text($tx, 'xact_id');
        $authorization = self::text($tx, 'authorization_code');
        $reference = self::text($tx, 'reference_code') ?: $transaction;
        $type = self::text($tx, 'transaction_type');
        $successful = ($tx['is_succeed'] ?? false) === true;
        $reversed = ($tx['reversed'] ?? false) === true;
        $cancelled = strtolower(self::text($tx, 'cancel_status'));

        if ($reversed || in_array($type, ['2', '5', '6'], true)) {
            $status = Status::CANCELLED;
            if (str_contains($cancelled, 'iade') || str_contains($cancelled, 'refund')) {
                $status = Status::REFUNDED;
            }

            return new Result(
                status: $status,
                order: $orderId,
                transaction: $transaction !== '' ? $transaction : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $reference !== '' ? $reference : null,
                raw: $res,
            );
        }

        if ($successful) {
            $status = $type === '3' ? Status::AUTHORIZED : Status::PAID;

            $decimal = self::text($tx, 'amount');
            $remaining = self::text($tx, 'reversal_remain_amount');
            if ($decimal !== '' && $remaining !== '') {
                try {
                    $orig = Money::of($decimal, Currency::TRY);
                    $remain = Money::of($remaining, Currency::TRY);
                    if ($orig->amount > 0 && $remain->amount < $orig->amount) {
                        $status = $remain->amount <= 0
                            ? Status::REFUNDED
                            : Status::PARTIAL;
                    }
                } catch (InvalidArgumentException) {
                    // Format uyuşmazlığı: mevcut durum korunur
                }
            }

            return new Result(
                status: $status,
                order: $orderId,
                transaction: $transaction !== '' ? $transaction : null,
                auth: $authorization !== '' ? $authorization : null,
                reference: $reference !== '' ? $reference : null,
                raw: $res,
            );
        }

        $reason = self::text($tx, 'code') ?: $code;
        $message = self::text($tx, 'message') ?: self::text($res, 'message');

        return new Result(
            status: Status::DECLINED,
            order: $orderId,
            transaction: $transaction !== '' ? $transaction : null,
            error: Codes::map($reason, $message !== '' ? $message : null),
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
        $res = $this->json('/v1/ratio/Get', [
            'bin' => $clean,
            'amount' => (string) $amount->amount,
            'addcomission_to_amount' => true,
        ], 'inst-' . $clean, $amount);

        if ($res instanceof Result || self::text($res, 'code') !== '0') {
            return [];
        }

        $data = isset($res['data']) && is_array($res['data']) ? $res['data'] : [];
        $options = [];

        foreach ($data as $bank) {
            if (!is_array($bank)) {
                continue;
            }
            /** @var array<string, mixed> $bank */
            $program = self::text($bank, 'bank_name') ?: null;
            $ratios = isset($bank['ratio']) && is_array($bank['ratio']) ? $bank['ratio'] : [];
            foreach ($ratios as $r) {
                if (!is_array($r)) {
                    continue;
                }
                /** @var array<string, mixed> $r */
                $count = (int) self::text($r, 'instalment');
                $decimal = self::text($r, 'total_amount');
                if ($count < 1 || $decimal === '') {
                    continue;
                }

                $total = Money::of($decimal, $amount->currency);
                $each = new Money(intdiv($total->amount + $count - 1, $count), $amount->currency);
                $options[] = new Installment(
                    count: $count,
                    total: $total,
                    each: $each,
                    program: $program,
                );
            }
        }

        return $options;
    }

    /**
     * Send a JSON request and decode the provider response.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|Result
     */
    private function json(string $path, array $payload, string $order, ?Money $amount = null): array|Result
    {
        try {
            $response = $this->transport->send(new Http\Request(
                method: 'POST',
                url: $this->api . $path,
                headers: [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Authorization' => 'Basic ' . $this->secret,
                ],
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
                error: new Error(code: Code::UNAVAILABLE, detail: 'Paynet JSON yanıtı ayrıştırılamadı.'),
            );
        }

        if (!is_array($decoded)) {
            return new Result(
                status: Status::UNKNOWN,
                order: $order,
                amount: $amount,
                error: new Error(code: Code::UNAVAILABLE, detail: 'Paynet yanıtı geçersiz.'),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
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
