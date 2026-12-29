<?php

declare(strict_types=1);

namespace Vpos\Statement;

use DateInterval;
use DateTimeImmutable;
use JsonException;
use Vpos\Contract\Statement;
use Vpos\Contract\Transport;
use Vpos\Enum\Currency;
use Vpos\Enum\Direction;
use Vpos\Failure\Config;
use Vpos\Failure\Failure;
use Vpos\Http;
use Vpos\Http\Curl;
use Vpos\Payment\Account;
use Vpos\Payment\Money;
use Vpos\Support\Iban;

/** Retrieves Garanti BBVA account activity in dated pages. */
final class Garanti implements Statement
{
    private const string BASE = 'https://apis.garantibbva.com.tr';
    private const int DAYS = 30;
    private const int LIMIT = 500;

    private readonly string $client;
    private readonly string $secret;
    private readonly string $consent;
    private readonly string $unit;
    private readonly string $account;
    private readonly int $limit;
    private readonly string $base;
    private readonly Transport $transport;

    /**
     * Configure statement access and validate the page size.
     *
     * @throws Config If provider settings are incomplete or invalid.
     */
    public function __construct(
        string $clientId,
        #[\SensitiveParameter] string $clientSecret,
        string $consentId,
        string $unitNum,
        string $accountNum,
        ?Transport $transport = null,
        string $baseUrl = self::BASE,
        int $pageSize = self::LIMIT,
    ) {
        if ($clientId === '' || $clientSecret === '' || $consentId === '' || $unitNum === '' || $accountNum === '') {
            throw new Config('Garanti BBVA hesap hareketi için clientId, clientSecret, consentId, unitNum ve accountNum zorunludur.');
        }

        if ($pageSize < 1 || $pageSize > self::LIMIT) {
            throw new Config(sprintf('Garanti BBVA pageSize 1 ile %d arasında olmalıdır.', self::LIMIT));
        }

        $this->client = $clientId;
        $this->secret = $clientSecret;
        $this->consent = $consentId;
        $this->unit = $unitNum;
        $this->account = $accountNum;
        $this->limit = $pageSize;
        $this->base = rtrim($baseUrl, '/');
        $this->transport = $transport ?? new Curl();
    }

    /**
     * Retrieve account activity for the requested date range.
     *
     * @return list<Transaction>
     * @throws Config If the date range is reversed.
     */
    public function transactions(Account $account, DateTimeImmutable $from, DateTimeImmutable $to): iterable
    {
        if ($to < $from) {
            throw new Config('Bitiş tarihi başlangıç tarihinden önce olamaz.');
        }

        $results = [];
        $start = $from;

        while ($start <= $to) {
            $end = $start->add(new DateInterval('P' . self::DAYS . 'D'));
            if ($end > $to) {
                $end = $to;
            }

            $page = 1;
            while (true) {
                $token = $this->token();
                $items = $this->page($token, $account->iban, $start, $end, $page);

                foreach ($items as $item) {
                    $results[] = $this->transaction($account->iban, $item);
                }

                if (count($items) < $this->limit) {
                    break;
                }

                $page++;
            }

            if ($end >= $to) {
                break;
            }

            $start = $end->add(new DateInterval('PT1S'));
        }

        return $results;
    }

    /**
     * Obtain a single-use access token.
     *
     * @throws Config If authorization fails.
     * @throws Failure If the provider rejects the request or returns invalid data.
     */
    private function token(): string
    {
        $response = $this->transport->send(new Http\Request(
            method: 'POST',
            url: $this->base . '/auth/oauth/v2/token',
            headers: [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Authorization' => 'Basic ' . base64_encode($this->client . ':' . $this->secret),
            ],
            body: http_build_query([
                'grant_type' => 'client_credentials',
                'scope' => 'oob',
            ]),
        ));

        if ($response->status === 401) {
            throw new Config('Garanti BBVA OAuth kimlik doğrulaması başarısız (HTTP 401).');
        }

        if ($response->status === 429) {
            throw new Failure('Garanti BBVA OAuth istek limiti aşıldı (HTTP 429).');
        }

        $decoded = $this->decode($response->body, 'Garanti BBVA OAuth token yanıtı ayrıştırılamadı.');
        $token = self::text($decoded, 'access_token');
        if ($token === '') {
            throw new Failure('Garanti BBVA OAuth yanıtında access_token bulunamadı.');
        }

        return $token;
    }

    /**
     * Fetch one page of statement entries.
     *
     * @return list<array<string, mixed>>
     * @throws Config If authorization fails.
     * @throws Failure If the provider rejects the request or returns invalid data.
     */
    private function page(
        string $token,
        string $iban,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        int $page,
    ): array {
        $payload = [
            'consentId' => $this->consent,
            'startDate' => $start->format('Y-m-d\TH:i:s.v'),
            'endDate' => $end->format('Y-m-d\TH:i:s.v'),
            'IBAN' => $iban,
            'unitNum' => $this->unit,
            'accountNum' => $this->account,
            'pageIndex' => $page,
            'pageSize' => $this->limit,
        ];

        $response = $this->transport->send(new Http\Request(
            method: 'POST',
            url: $this->base . '/balancesandmovements/accountinformation/transaction/v1/gettransactions',
            headers: [
                'Content-Type' => 'application/json; charset=utf-8',
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ],
            body: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ));

        if ($response->status === 401) {
            throw new Config('Garanti BBVA hesap hareketi yetkilendirme hatası (HTTP 401).');
        }

        if ($response->status === 429) {
            throw new Failure('Garanti BBVA hesap hareketi istek limiti aşıldı (HTTP 429).');
        }

        $decoded = $this->decode($response->body, 'Garanti BBVA hesap hareketi yanıtı ayrıştırılamadı.');

        $reason = self::text($decoded, 'reasonCode');
        if ($reason !== '' && $reason !== '0') {
            $message = match ($reason) {
                '4' => 'Garanti BBVA consentId eşleşmiyor (reasonCode: 4).',
                '6' => 'Garanti BBVA hesap bilgisi hatalı (reasonCode: 6).',
                '13' => 'Garanti BBVA IBAN uyumsuz (reasonCode: 13).',
                '18' => 'Garanti BBVA tarih aralığı 30 günü aşıyor (reasonCode: 18).',
                '30' => 'Garanti BBVA sayfa boyutu sınırı aşıldı (reasonCode: 30).',
                default => sprintf('Garanti BBVA hesap hareketi hatası (reasonCode: %s).', $reason),
            };

            throw new Failure($message);
        }

        $rows = $decoded['transactions'] ?? ($decoded['transactionList'] ?? []);
        if (!is_array($rows)) {
            return [];
        }

        $list = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $list[] = $row;
            }
        }

        return $list;
    }

    /**
     * Normalize a statement row into a ledger entry.
     *
     * @param array<string, mixed> $item
     */
    private function transaction(string $iban, array $item): Transaction
    {
        $indicator = strtoupper(self::text($item, 'txnCreditDebitIndicator'));
        $direction = $indicator === 'A' ? Direction::CREDIT : Direction::DEBIT;

        $code = strtoupper(self::text($item, 'currencyCode'));
        $currency = $code === 'TL' || $code === ''
            ? Currency::TRY
            : (Currency::tryFrom($code) ?? Currency::TRY);

        $decimal = self::text($item, 'amount');
        $absolute = ltrim($decimal, '+-');
        $money = Money::of($absolute !== '' ? $absolute : '0.00', $currency);

        $timestamp = self::text($item, 'activityDate');
        $date = $timestamp !== '' ? new DateTimeImmutable($timestamp) : new DateTimeImmutable();

        $explanation = self::text($item, 'explanation');
        $enrichment = isset($item['enrichmentInformation']) && is_array($item['enrichmentInformation'])
            ? $item['enrichmentInformation']
            : [];
        /** @var array<string, mixed> $enrichment */

        $name = self::text($enrichment, 'counterpartyName')
            ?: (self::text($enrichment, 'senderName') ?: null);
        $source = self::text($enrichment, 'counterpartyIban')
            ?: self::text($enrichment, 'senderIban');
        $sender = $source !== '' ? Iban::normalize($source) : null;

        $key = self::key($iban, $item, $direction, $money, $timestamp, $explanation);

        return new Transaction(
            key: $key,
            iban: $iban,
            direction: $direction,
            amount: $money,
            date: $date,
            description: $explanation,
            sender: $name,
            from: $sender,
            raw: $item,
        );
    }

    /**
     * Build a deduplication key because transactionId identifies a category.
     *
     * @param array<string, mixed> $item
     */
    private static function key(
        string $iban,
        array $item,
        Direction $direction,
        Money $amount,
        string $timestamp,
        string $explanation,
    ): string {
        $reference = self::text($item, 'transactionReferenceId');
        $instance = self::text($item, 'transactionInstanceId');
        $type = self::text($item, 'transactionId');

        $parts = [
            Iban::normalize($iban),
            $reference,
            $instance,
            $timestamp,
            $direction->value,
            (string) $amount->amount,
            $amount->currency->value,
            $type,
        ];

        $timed = str_contains($timestamp, 'T') || str_contains($timestamp, ':');
        if ($reference === '' && !$timed) {
            $parts[] = self::text($item, 'balance');
            $parts[] = $explanation;
        }

        return hash('sha256', implode('|', $parts));
    }

    /**
     * Decode a JSON response or report an invalid statement payload.
     *
     * @return array<string, mixed>
     * @throws Failure If the provider rejects the request or returns invalid data.
     */
    private function decode(string $body, string $message): array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new Failure($message, previous: $e);
        }

        if (!is_array($decoded)) {
            throw new Failure($message);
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
