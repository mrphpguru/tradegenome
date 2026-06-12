<?php

namespace Tests\Unit\Domain\Dataset;

use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use Tests\TestCase;

class DatasetIdTest extends TestCase
{
    public function test_key_is_the_stable_composite_of_all_four_parts(): void
    {
        $id = new DatasetId(DatasetKind::OptionChain, 'NIFTY', DataSource::KotakLive, Granularity::PerCapture);

        $this->assertSame('option_chain:NIFTY:kotak_live:per_capture', $id->key());
        $this->assertSame($id->key(), (string) $id);
    }

    public function test_equality_is_by_composite_key(): void
    {
        $a = new DatasetId(DatasetKind::Future, 'BANKNIFTY', DataSource::Bhavcopy, Granularity::D1);
        $b = new DatasetId(DatasetKind::Future, 'BANKNIFTY', DataSource::Bhavcopy, Granularity::D1);
        $c = new DatasetId(DatasetKind::Future, 'BANKNIFTY', DataSource::KotakLive, Granularity::D1);

        $this->assertTrue($a->equals($b));
        $this->assertFalse($a->equals($c)); // different source
    }
}
