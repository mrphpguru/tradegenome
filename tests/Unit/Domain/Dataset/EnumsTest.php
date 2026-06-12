<?php

namespace Tests\Unit\Domain\Dataset;

use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use Tests\TestCase;

class EnumsTest extends TestCase
{
    public function test_data_source_maps_from_the_legacy_capture_source_column(): void
    {
        $this->assertSame(DataSource::KotakLive, DataSource::fromCaptureSource('kotak'));
        $this->assertSame(DataSource::Bhavcopy, DataSource::fromCaptureSource('bhavcopy'));
        $this->assertSame(DataSource::Seed, DataSource::fromCaptureSource('seed'));
        $this->assertSame(DataSource::Derived, DataSource::fromCaptureSource('anything-else')); // safe default
    }

    public function test_granularity_bar_length_and_intraday_flag(): void
    {
        $this->assertSame(5, Granularity::M5->barLengthMinutes());
        $this->assertSame(60, Granularity::H1->barLengthMinutes());
        $this->assertTrue(Granularity::M5->isIntraday());

        // No fixed bar length → not intraday.
        $this->assertNull(Granularity::PerCapture->barLengthMinutes());
        $this->assertNull(Granularity::D1->barLengthMinutes());
        $this->assertFalse(Granularity::PerCapture->isIntraday());
        $this->assertFalse(Granularity::Tick->isIntraday());
    }
}
