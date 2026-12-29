<?php

declare(strict_types=1);

namespace Vpos\Failure;

use RuntimeException;

/** Base exception for payment integration failures. */
class Failure extends RuntimeException
{
}
