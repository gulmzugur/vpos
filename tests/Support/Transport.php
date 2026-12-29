<?php

declare(strict_types=1);

namespace Vpos\Tests\Support;

use RuntimeException;
use Vpos\Contract;
use Vpos\Failure\Transport as Network;
use Vpos\Http;

final class Transport implements Contract\Transport
{
    /** @var list<Http\Response|Network> */
    private array $queue = [];

    /** @var list<Http\Request> */
    private array $requests = [];

    public function reply(Http\Response $response): self
    {
        $this->queue[] = $response;

        return $this;
    }

    public function fail(Network $exception): self
    {
        $this->queue[] = $exception;

        return $this;
    }

    public function send(Http\Request $request): Http\Response
    {
        $this->requests[] = $request;

        if ($this->queue === []) {
            throw new RuntimeException('FakeTransport kuyruğu boş.');
        }

        $next = array_shift($this->queue);
        if ($next instanceof Network) {
            throw $next;
        }

        return $next;
    }

    /**
     * @return list<Http\Request>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    public function count(): int
    {
        return count($this->requests);
    }
}
