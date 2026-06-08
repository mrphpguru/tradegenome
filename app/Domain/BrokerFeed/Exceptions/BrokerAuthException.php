<?php

namespace App\Domain\BrokerFeed\Exceptions;

use RuntimeException;

/**
 * Authentication-specific failure (bad credentials, invalid TOTP, expired
 * session that could not be refreshed). Carries no token material.
 */
class BrokerAuthException extends RuntimeException
{
}
