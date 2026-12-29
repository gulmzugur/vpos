<?php

declare(strict_types=1);

namespace Examples;

use LogicException;
use Vpos\Contract;
use Vpos\Failure\Transport as Network;
use Vpos\Http\Request;
use Vpos\Http\Response;

/** Serve local responses by HTTP method and path without opening a connection. */
final readonly class Transport implements Contract\Transport
{
    /** @param array<string, array<string, mixed>|Response|Network> $routes */
    public function __construct(private array $routes = [])
    {
    }

    /** Fail on unexpected traffic instead of falling back to a live request. */
    public function send(Request $request): Response
    {
        $route = $request->method . ' ' . parse_url($request->url, PHP_URL_PATH);
        $reply = $this->routes[$route] ?? throw new LogicException('Beklenmeyen HTTP isteği.');

        if ($reply instanceof Network) {
            throw $reply;
        }

        return $reply instanceof Response
            ? $reply
            : new Response(200, json_encode($reply, JSON_THROW_ON_ERROR), ['content-type' => 'application/json']);
    }
}
