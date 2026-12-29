<?php

declare(strict_types=1);

namespace Vpos;

use Vpos\Config\Manifest;
use Vpos\Contract\Driver;
use Vpos\Contract\Transport;
use Vpos\Driver\Fake;
use Vpos\Driver\Provider;
use Vpos\Enum\Currency;
use Vpos\Failure\Config;
use Vpos\Failure\Unsupported;
use Vpos\Http\Curl;
use Vpos\Payment\Bin;
use Vpos\Payment\Card;
use Vpos\Payment\Installment;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;
use Vpos\Payment\Stored;

/**
 * Dispatches payment operations to the selected provider.
 *
 * @phpstan-import-type Definition from Provider
 * @phpstan-import-type Settings from Provider
 */
final class Vpos
{
    /**
     * Bind a driver to its allowed currencies.
     *
     * @param list<Currency> $currencies
     */
    private function __construct(
        private readonly string $provider,
        private readonly Driver $driver,
        private readonly array $currencies,
    ) {
    }

    /**
     * Configure a driver and validate its credentials.
     *
     * @param array<string, mixed> $credentials
     * @throws Config If the provider or its settings are invalid.
     */
    public static function make(
        string $provider,
        #[\SensitiveParameter] array $credentials,
        bool $sandbox = false,
        ?Transport $transport = null,
    ): self {
        $selected = new Provider($provider);
        $currencies = self::currencies($credentials, $selected->manifest);
        $driver = $selected->driver($credentials, $sandbox, $transport ?? new Curl());

        return new self($provider, $driver, $currencies);
    }

    /**
     * Register an application driver or override a built-in provider.
     *
     * @param class-string<Driver> $driverClass
     * @param Settings $definition
     * @throws Config If the identifier or driver is invalid.
     */
    public static function extend(string $provider, string $driverClass, array $definition = []): void
    {
        Provider::extend($provider, $driverClass, $definition);
    }

    /** Clear provider overrides. */
    public static function reset(): void
    {
        Provider::reset();
    }

    /** Create a gateway backed by an in-memory driver. */
    public static function fake(?Fake $driver = null): self
    {
        $fake = $driver ?? new Fake();

        return new self($fake->provider, $fake, $fake::manifest()->currencies);
    }

    /**
     * List built-in providers and application overrides.
     *
     * @return array<string, Definition>
     */
    public static function providers(): array
    {
        return Provider::all();
    }

    /** Access the configured driver. */
    public function driver(): Driver
    {
        return $this->driver;
    }

    /** Describe credentials, operations and supported currencies. */
    public function manifest(): Manifest
    {
        return $this->driver::manifest();
    }

    /**
     * Start a payment and return its outcome or next action.
     *
     * @throws Config If the currency is not enabled.
     */
    public function pay(Request $request): Result
    {
        $this->check($request->amount->currency);

        return $this->driver->pay($request);
    }

    /**
     * Process a callback against the saved payment state.
     *
     * @param array<string, mixed> $callback
     * @throws Unsupported If the driver lacks this operation.
     */
    public function complete(Pending $pending, array $callback): Result
    {
        if (!$this->driver instanceof Contract\Payment\Complete) {
            throw $this->unsupported(__FUNCTION__);
        }

        $this->validate($pending);

        return $this->driver->complete($pending, $callback);
    }

    /**
     * Look up the provider's current status for an order.
     *
     * @throws Unsupported If the driver lacks this operation.
     */
    public function query(string $orderId): Result
    {
        if (!$this->driver instanceof Contract\Payment\Query) {
            throw $this->unsupported(__FUNCTION__);
        }

        return $this->driver->query($orderId);
    }

    /**
     * Void the original transaction.
     *
     * @throws Unsupported If the driver lacks this operation.
     * @throws Config If the currency is not enabled.
     */
    public function cancel(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if (!$this->driver instanceof Contract\Payment\Cancel) {
            throw $this->unsupported(__FUNCTION__);
        }

        if ($amount !== null) {
            $this->check($amount->currency);
        }

        return $this->driver->cancel($orderId, $amount, $reference);
    }

    /**
     * Return the requested amount to the payer.
     *
     * @throws Unsupported If the driver lacks this operation.
     * @throws Config If the currency is not enabled.
     */
    public function refund(string $orderId, Money $amount, ?string $reference = null): Result
    {
        if (!$this->driver instanceof Contract\Payment\Refund) {
            throw $this->unsupported(__FUNCTION__);
        }

        $this->check($amount->currency);

        return $this->driver->refund($orderId, $amount, $reference);
    }

    /**
     * Collect all or part of an authorized amount.
     *
     * @throws Unsupported If the driver lacks this operation.
     * @throws Config If the currency is not enabled.
     */
    public function capture(string $orderId, ?Money $amount = null, ?string $reference = null): Result
    {
        if (!$this->driver instanceof Contract\Payment\Capture) {
            throw $this->unsupported(__FUNCTION__);
        }

        if ($amount !== null) {
            $this->check($amount->currency);
        }

        return $this->driver->capture($orderId, $amount, $reference);
    }

    /**
     * List available installment plans for the BIN and amount.
     *
     * @return list<Installment>
     * @throws Unsupported If the driver lacks this operation.
     * @throws Config If the currency is not enabled.
     */
    public function installments(string $bin, Money $amount): array
    {
        if (!$this->driver instanceof Contract\Card\Installment) {
            throw $this->unsupported(__FUNCTION__);
        }

        $this->check($amount->currency);

        return $this->driver->installments($bin, $amount);
    }

    /**
     * Look up issuer and card details for a BIN.
     *
     * @throws Unsupported If the driver lacks this operation.
     */
    public function bin(string $bin): ?Bin
    {
        if (!$this->driver instanceof Contract\Card\Bin) {
            throw $this->unsupported(__FUNCTION__);
        }

        return $this->driver->bin($bin);
    }

    /**
     * Tokenize a customer's card with the provider.
     *
     * @throws Unsupported If the driver lacks this operation.
     */
    public function store(Card $card, string $customerReference): Stored
    {
        if (!$this->driver instanceof Contract\Card\Store) {
            throw $this->unsupported(__FUNCTION__);
        }

        return $this->driver->store($card, $customerReference);
    }

    /**
     * Remove a saved card from the customer's account.
     *
     * @throws Unsupported If the driver lacks this operation.
     */
    public function forget(string $cardToken, string $customerReference): bool
    {
        if (!$this->driver instanceof Contract\Card\Store) {
            throw $this->unsupported(__FUNCTION__);
        }

        return $this->driver->forget($cardToken, $customerReference);
    }

    /**
     * Charge a stored payment method.
     *
     * @throws Unsupported If the driver lacks this operation.
     * @throws Config If the currency is not enabled.
     */
    public function recur(Request $request): Result
    {
        if (!$this->driver instanceof Contract\Payment\Recur) {
            throw $this->unsupported(__FUNCTION__);
        }

        $this->check($request->amount->currency);

        return $this->driver->recur($request);
    }

    /**
     * Create a checkout link for the order.
     *
     * @throws Unsupported If the driver lacks this operation.
     * @throws Config If the currency is not enabled.
     */
    public function link(Request $request): Result
    {
        if (!$this->driver instanceof Contract\Payment\Link) {
            throw $this->unsupported(__FUNCTION__);
        }

        $this->check($request->amount->currency);

        return $this->driver->link($request);
    }

    /**
     * Process a provider notification with its original headers.
     *
     * @param array<string, string> $headers
     * @throws Unsupported If the driver lacks this operation.
     */
    public function webhook(string $payload, array $headers): Result
    {
        if (!$this->driver instanceof Contract\Payment\Webhook) {
            throw $this->unsupported(__FUNCTION__);
        }

        return $this->driver->webhook($payload, $headers);
    }

    /**
     * Compare the received amount with the pending transfer.
     *
     * @throws Unsupported If the driver lacks this operation.
     */
    public function confirm(Pending $pending, Money $received): Result
    {
        if (!$this->driver instanceof Contract\Payment\Confirm) {
            throw $this->unsupported(__FUNCTION__);
        }

        $this->validate($pending);

        return $this->driver->confirm($pending, $received);
    }

    /** Check the original provider and currency before dispatching a pending payment. */
    private function validate(Pending $pending): void
    {
        if ($pending->provider !== $this->provider) {
            throw new Config('Bekleyen ödeme seçilen sağlayıcıya ait değil.');
        }

        $this->check($pending->amount->currency);
    }

    /**
     * Resolve configured currency codes or use the driver defaults.
     *
     * @param array<string, mixed> $credentials
     * @return list<Currency>
     * @throws Config If the currency list is invalid.
     */
    private static function currencies(array $credentials, Manifest $manifest): array
    {
        if (!isset($credentials['currencies'])) {
            return $manifest->currencies;
        }

        if (!is_array($credentials['currencies']) || $credentials['currencies'] === []) {
            throw new Config('currencies ayarı boş olmayan bir para birimi listesi olmalıdır.');
        }

        $resolved = [];
        foreach ($credentials['currencies'] as $item) {
            if ($item instanceof Currency) {
                $resolved[] = $item;
            } elseif (is_string($item)) {
                $currency = Currency::tryFrom(strtoupper(trim($item)));
                if ($currency === null) {
                    throw new Config(sprintf('Geçersiz para birimi: "%s".', $item));
                }
                $resolved[] = $currency;
            } else {
                throw new Config('currencies öğeleri Currency enum veya ISO 4217 kodu olmalıdır.');
            }
        }

        return $resolved;
    }

    /**
     * Reject currencies outside the configured list.
     *
     * @throws Config If the currency is not enabled.
     */
    private function check(Currency $currency): void
    {
        if (!in_array($currency, $this->currencies, true)) {
            throw new Config(
                sprintf(
                    '"%s" sürücüsü %s para birimini desteklemiyor.',
                    $this->driver::manifest()->driver,
                    $currency->value,
                ),
            );
        }
    }

    /** Build an error for an unavailable operation. */
    private function unsupported(string $operation): Unsupported
    {
        return new Unsupported(
            sprintf(
                '"%s" sürücüsü "%s" işlemini desteklemiyor.',
                $this->driver::manifest()->driver,
                $operation,
            ),
        );
    }
}
