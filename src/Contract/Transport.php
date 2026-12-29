<?php

declare(strict_types=1);

namespace Vpos\Contract;

use Vpos\Failure\Transport as Network;
use Vpos\Http\Request;
use Vpos\Http\Response;

/** Sends HTTP requests on behalf of payment drivers. */
interface Transport
{
    /**
     * Send the request or report a transport failure.
     *
     * @throws Network
     */
    public function send(Request $request): Response;
}
