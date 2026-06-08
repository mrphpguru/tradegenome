<?php

namespace App\Domain\BrokerFeed\Enums;

enum BrokerProvider: string
{
    case SmartApi = 'smartapi';
    case KotakNeo = 'kotak_neo';

    public function label(): string
    {
        return match ($this) {
            self::SmartApi => 'Angel One SmartAPI',
            self::KotakNeo => 'Kotak Neo',
        };
    }
}
