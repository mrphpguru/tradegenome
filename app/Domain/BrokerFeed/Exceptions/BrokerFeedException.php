<?php

namespace App\Domain\BrokerFeed\Exceptions;

use RuntimeException;

/**
 * Transport / protocol failure talking to the broker (network, HTTP error,
 * rate limit). Distinct from BrokerAuthException so callers can retry
 * transport issues without treating them as a credential problem.
 */
class BrokerFeedException extends RuntimeException
{
}
