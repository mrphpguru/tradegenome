<?php

namespace App\Domain\Validation\Enums;

/**
 * Lifecycle of a forward test (Validation context, FT-1). Transitions go through the deployer/
 * service, never raw assignment: active ⇄ paused, and active|paused → stopped (terminal).
 */
enum ForwardTestStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case Stopped = 'stopped';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function isLive(): bool
    {
        return $this === self::Active;
    }
}
