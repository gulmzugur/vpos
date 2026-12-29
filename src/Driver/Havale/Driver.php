<?php

declare(strict_types=1);

namespace Vpos\Driver\Havale;

use DateInterval;
use DateTimeImmutable;
use Throwable;
use Vpos\Config\Credentials;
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
use Vpos\Payment\Account;
use Vpos\Payment\Error;
use Vpos\Payment\Instructions;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;

/**
 * Prepares and confirms bank transfers without a remote gateway.
 *
 * @phpstan-import-type Settings from Provider
 */
final class Driver implements
    Contract\Driver,
    Contract\Payment\Confirm
{
    private const string ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** @var list<Account> */
    private readonly array $accounts;
    private readonly string $instructions;
    private readonly ?DateInterval $ttl;
    private readonly string $prefix;

    /**
     * Validate transfer instructions and active bank accounts.
     *
     * @param array<string, mixed> $credentials
     * @param Settings $definition
     * @throws Config If provider settings are incomplete or invalid.
     */
    public function __construct(
        #[\SensitiveParameter] array $credentials,
        array $definition,
        bool $sandbox,
        Transport $transport,
        private readonly string $provider,
    ) {
        // Ortak sürücü imzasındaki ağ ayarları havalede kullanılmaz.
        $_ = [$definition, $sandbox, $transport];
        unset($_);

        $settings = new Credentials(self::manifest(), $credentials);

        $accounts = $settings->value('accounts');
        if (!is_array($accounts) || $accounts === []) {
            throw new Config('Havale sürücüsü için en az bir banka hesabı tanımlanmalıdır.');
        }

        $parsed = [];
        $active = 0;
        foreach ($accounts as $item) {
            $account = $this->account($item);
            if ($account->instructions !== null && !str_contains($account->instructions, '{reference}')) {
                throw new Config(sprintf('"%s" hesabının talimatı {reference} yer tutucusu içermelidir.', $account->id));
            }
            if ($account->active) {
                $active++;
            }
            $parsed[] = $account;
        }

        if ($active === 0) {
            throw new Config('Havale sürücüsü için en az bir aktif banka hesabı gereklidir.');
        }

        $instructions = $settings->value('instructions');
        if (!is_string($instructions) || trim($instructions) === '') {
            throw new Config('Havale sürücüsü için "instructions" alanı zorunludur.');
        }

        if (!str_contains($instructions, '{reference}')) {
            throw new Config('Havale talimatı {reference} yer tutucusu içermelidir.');
        }

        $ttl = null;
        $duration = $settings->value('ttl');
        if (is_string($duration) && trim($duration) !== '') {
            try {
                $ttl = new DateInterval(trim($duration));
            } catch (Throwable $e) {
                throw new Config(sprintf('Geçersiz "ttl" süresi: "%s".', $duration), previous: $e);
            }
        }

        $prefix = $settings->value('prefix');
        $prefix = is_string($prefix) && trim($prefix) !== ''
            ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $prefix) ?? 'VPOS')
            : 'VPOS';

        $this->accounts = $parsed;
        $this->instructions = $instructions;
        $this->ttl = $ttl;
        $this->prefix = $prefix !== '' ? $prefix : 'VPOS';
    }

    /** Describe credentials, operations and supported currencies. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            driver: 'havale',
            fields: [
                new Field('accounts', 'Banka hesapları (id, bank, holder, iban, currency, active)', required: true),
                new Field('instructions', 'Ödeme talimatı ({reference} içermeli)', required: true),
                new Field('expires_in', 'Son ödeme süresi (ISO 8601, örn. P3D)', required: false, path: 'ttl'),
                new Field('reference_prefix', 'Açıklama kodu ön eki (varsayılan: VPOS)', required: false, path: 'prefix'),
            ],
            capabilities: [
                Capability::MANUAL,
            ],
            currencies: Currency::cases(),
        );
    }

    /**
     * Prepare transfer instructions and a pending payment.
     *
     * @throws Config If required payment details are missing or invalid.
     */
    public function pay(Request $request): Result
    {
        $matching = array_values(array_filter(
            $this->accounts,
            static fn (Account $account): bool => $account->active && $account->currency === $request->amount->currency,
        ));

        if ($request->account !== null && $request->account !== '') {
            $matching = array_values(array_filter(
                $matching,
                static fn (Account $account): bool => $account->id === $request->account,
            ));

            if ($matching === []) {
                throw new Config(sprintf(
                    'Seçilen "%s" hesabı "%s" para birimi için aktif değil veya bulunamadı.',
                    $request->account,
                    $request->amount->currency->value,
                ));
            }
        }

        if ($matching === []) {
            throw new Config(sprintf(
                '"%s" para birimi için aktif banka hesabı tanımlı değil.',
                $request->amount->currency->value,
            ));
        }

        $reference = $this->reference();
        $expiry = $this->ttl !== null ? (new DateTimeImmutable())->add($this->ttl) : null;
        $text = $this->render($matching, $request->amount, $reference, $expiry);

        $pending = new Pending(
            provider: $this->provider,
            order: $request->order,
            amount: $request->amount,
            capture: true,
            reference: $reference,
            expires: $expiry,
            context: [
                'accounts' => implode(',', array_map(static fn (Account $a): string => $a->id, $matching)),
                'ibans' => implode(',', array_map(static fn (Account $a): string => $a->iban, $matching)),
            ],
        );

        $instructions = new Instructions(
            text: $text,
            accounts: $matching,
            reference: $reference,
            expires: $expiry,
        );

        return new Result(
            status: Status::PENDING,
            order: $request->order,
            amount: $request->amount,
            pending: $pending,
            instructions: $instructions,
        );
    }

    /** Verify the transfer against the expected payment. */
    public function confirm(Pending $pending, Money $received): Result
    {
        if ($received->currency !== $pending->amount->currency) {
            return new Result(
                status: Status::PENDING,
                order: $pending->order,
                amount: $pending->amount,
                pending: $pending,
                error: new Error(
                    code: Code::HONOR,
                    remote: 'CURRENCY_MISMATCH',
                    detail: sprintf(
                        'Alınan para birimi (%s) beklenen para birimiyle (%s) uyuşmuyor; elle inceleme gerekir.',
                        $received->currency->value,
                        $pending->amount->currency->value,
                    ),
                ),
            );
        }

        if ($received->amount !== $pending->amount->amount) {
            return new Result(
                status: Status::PENDING,
                order: $pending->order,
                amount: $pending->amount,
                pending: $pending,
                error: new Error(
                    code: Code::HONOR,
                    remote: $received->amount < $pending->amount->amount ? 'UNDERPAYMENT' : 'OVERPAYMENT',
                    detail: sprintf(
                        'Alınan tutar (%s) beklenen tutarla (%s) birebir eşleşmiyor; elle inceleme gerekir.',
                        $received->format(),
                        $pending->amount->format(),
                    ),
                ),
            );
        }

        return new Result(
            status: Status::PAID,
            order: $pending->order,
            amount: $pending->amount,
            transaction: $pending->reference,
        );
    }

    /**
     * Format transfer instructions for eligible accounts.
     *
     * @param list<Account> $accounts
     */
    private function render(
        array $accounts,
        Money $amount,
        string $reference,
        ?DateTimeImmutable $expiry,
    ): string {
        $template = count($accounts) === 1 && $accounts[0]->instructions !== null
            ? $accounts[0]->instructions
            : $this->instructions;

        $expires = $expiry?->format('d.m.Y H:i') ?? '';
        $common = [
            '{amount}' => $amount->format(),
            '{currency}' => $amount->currency->value,
            '{reference}' => $reference,
            '{expires}' => $expires,
            '{expires_at}' => $expires,
        ];

        $text = strtr($template, $common);

        if (count($accounts) === 1) {
            return strtr($text, self::placeholders($accounts[0]));
        }

        $lines = preg_split("/\r\n|\n|\r/", $text);
        if ($lines === false) {
            return $text;
        }

        $rendered = [];
        foreach ($lines as $line) {
            if (self::placeholder($line)) {
                foreach ($accounts as $account) {
                    $rendered[] = strtr($line, self::placeholders($account));
                }
            } else {
                $rendered[] = $line;
            }
        }

        return implode("\n", $rendered);
    }

    /** Check whether a line contains account-specific fields. */
    private static function placeholder(string $line): bool
    {
        return str_contains($line, '{bank}')
            || str_contains($line, '{holder}')
            || str_contains($line, '{iban}');
    }

    /**
     * Build template substitutions for a single account.
     *
     * @return array<string, string>
     */
    private static function placeholders(Account $account): array
    {
        return [
            '{bank}' => $account->bank,
            '{holder}' => $account->holder,
            '{iban}' => $account->iban,
        ];
    }

    /** Generate a transfer reference with the configured prefix. */
    private function reference(): string
    {
        $alphabet = self::ALPHABET;
        $max = strlen($alphabet) - 1;
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= $alphabet[random_int(0, $max)];
        }

        return $this->prefix . '-' . $code;
    }

    /**
     * Validate and normalize a configured bank account.
     *
     * @throws Config If an account entry is invalid.
     */
    private function account(mixed $item): Account
    {
        if ($item instanceof Account) {
            return $item;
        }

        if (!is_array($item)) {
            throw new Config('Her banka hesabı Account veya dizi olmalıdır.');
        }

        $id = isset($item['id']) && is_string($item['id']) ? trim($item['id']) : '';
        $bank = isset($item['bank']) && is_string($item['bank']) ? trim($item['bank']) : '';
        $holder = isset($item['holder']) && is_string($item['holder']) ? trim($item['holder']) : '';
        $iban = isset($item['iban']) && is_string($item['iban']) ? trim($item['iban']) : '';
        $code = $item['currency'] ?? null;

        if ($code instanceof Currency) {
            $currency = $code;
        } elseif (is_string($code)) {
            $currency = Currency::tryFrom(strtoupper(trim($code)));
            if ($currency === null) {
                throw new Config(sprintf('Geçersiz para birimi: "%s".', $code));
            }
        } else {
            throw new Config('Banka hesabı için para birimi zorunludur.');
        }

        $active = isset($item['active']) ? (bool) $item['active'] : true;
        $instructions = isset($item['instructions']) && is_string($item['instructions']) && trim($item['instructions']) !== ''
            ? $item['instructions']
            : null;

        return new Account(
            id: $id,
            bank: $bank,
            holder: $holder,
            iban: $iban,
            currency: $currency,
            active: $active,
            instructions: $instructions,
        );
    }
}
