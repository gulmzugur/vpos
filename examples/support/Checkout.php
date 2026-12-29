<?php

declare(strict_types=1);

namespace Examples;

use Vpos\Config\Credentials;
use Vpos\Config\Endpoints;
use Vpos\Config\Field;
use Vpos\Config\Manifest;
use Vpos\Contract\Driver;
use Vpos\Contract\Transport;
use Vpos\Driver\Provider;
use Vpos\Enum\Capability;
use Vpos\Enum\Currency;
use Vpos\Enum\Status;
use Vpos\Failure\Unsupported;
use Vpos\Http;
use Vpos\Payment\Action;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;
use Vpos\Support\Xml;

/**
 * Start a hosted session with a fictional XML service.
 *
 * @phpstan-import-type Definition from Provider
 */
final readonly class Checkout implements Driver
{
    private Credentials $settings;
    private Endpoints $endpoints;

    /**
     * Resolve the credentials and URLs supplied by the provider.
     *
     * @param array<string, mixed> $credentials
     * @param Definition $definition
     */
    public function __construct(
        #[\SensitiveParameter] array $credentials,
        array $definition,
        bool $sandbox,
        private Transport $transport,
        private string $provider,
    ) {
        $this->settings = new Credentials(self::manifest(), $credentials);
        $this->endpoints = new Endpoints($definition, $sandbox, $provider);
    }

    /** Declare the API key and supported checkout currency. */
    public static function manifest(): Manifest
    {
        return new Manifest(
            'checkout',
            [new Field('key', 'API key', secret: true, path: 'api.key')],
            [Capability::HOSTED],
            [Currency::TRY],
        );
    }

    /** Exchange the order for a session and direct the customer to checkout. */
    public function pay(Request $request): Result
    {
        if (!$request->hosted || !$request->capture || $request->installments !== 1) {
            throw new Unsupported('Bu örnek yalnızca ödeme sayfasında tek çekimi destekler.');
        }

        $response = $this->transport->send(new Http\Request(
            method: 'POST',
            url: $this->endpoints->require('api'),
            headers: [
                'Authorization' => 'Bearer ' . $this->settings->string('api.key'),
                'Content-Type' => 'application/xml',
            ],
            body: Xml::build('Payment', [
                'Order' => $request->order,
                'Amount' => $request->amount->format(),
                'Currency' => $request->amount->currency->value,
            ]),
        ));

        $xml = $response->ok() ? Xml::parse($response->body) : null;
        $session = $xml === null ? null : Xml::text($xml, 'Session');
        if ($session === null || $session === '') {
            return new Result(Status::UNKNOWN, $request->order, $request->amount);
        }

        return new Result(
            Status::ACTION,
            $request->order,
            $request->amount,
            pending: new Pending($this->provider, $request->order, $request->amount, reference: $session),
            action: Action::redirect($this->endpoints->require('hosted') . '/' . rawurlencode($session)),
        );
    }
}
