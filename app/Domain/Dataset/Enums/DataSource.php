<?php

namespace App\Domain\Dataset\Enums;

/**
 * Provenance of a dataset — where the data originated (Dataset Explorer context).
 * Provenance is first-class: a reader stamps every series with its source so
 * consumers can reason about trust and apply the env-vs-provenance precedence
 * rule (see docs/IMP-1_BROKER_IMPORT.md §15).
 */
enum DataSource: string
{
    case SmartApiHistorical = 'smartapi_historical';
    case KotakLive          = 'kotak_live';
    case Bhavcopy           = 'bhavcopy';
    case Csv                = 'csv';
    case Derived            = 'derived';
    case Seed               = 'seed';
    case TwelveData         = 'twelvedata'; // global data vendor (forex, US equity, crypto) into instrument_bars

    /** Map the legacy `source` column on option_chain_captures onto a DataSource. */
    public static function fromCaptureSource(string $source): self
    {
        return match ($source) {
            'kotak'    => self::KotakLive,
            'bhavcopy' => self::Bhavcopy,
            'seed'     => self::Seed,
            default    => self::Derived,
        };
    }

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
