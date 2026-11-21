<?php

namespace App\Domain\BrokerFeed\Enums;

enum BrokerProvider: string
{
    case SmartApi = 'smartapi';
    case KotakNeo = 'kotak_neo';

    /** The provider named by `brokerfeed.default`, whose config key ('kotakneo') differs from the stored value ('kotak_neo'). */
    public static function fromConfigKey(string $key): self
    {
        return $key === 'kotakneo' ? self::KotakNeo : self::from($key);
    }

    public function label(): string
    {
        return match ($this) {
            self::SmartApi => 'Angel One SmartAPI',
            self::KotakNeo => 'Kotak Neo',
        };
    }
}
