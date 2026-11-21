<?php

namespace Tests\Unit\Domain\BrokerFeed;

use App\Domain\BrokerFeed\Enums\BrokerProvider;
use PHPUnit\Framework\TestCase;

class BrokerProviderTest extends TestCase
{
    public function test_every_documented_config_key_resolves(): void
    {
        $this->assertSame(BrokerProvider::KotakNeo, BrokerProvider::fromConfigKey('kotakneo'));
        $this->assertSame(BrokerProvider::KotakNeo, BrokerProvider::fromConfigKey('kotak_neo'));
        $this->assertSame(BrokerProvider::SmartApi, BrokerProvider::fromConfigKey('smartapi'));
    }
}
