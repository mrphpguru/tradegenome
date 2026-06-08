<?php

namespace App\Domain\MarketData\Jobs;

use App\Domain\MarketData\Services\ScripMasterImporter;
use App\Domain\MarketData\Services\SmartApiScripMasterSource;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Queued instrument-master refresh — the scrip-master fetch (~160k rows) is too
 * heavy for a web request, so the admin UI dispatches this instead of blocking.
 */
class SyncInstrumentMasterJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    /** @param array<int, string>|null $segments */
    public function __construct(private readonly ?array $segments = null) {}

    public function handle(SmartApiScripMasterSource $source, ScripMasterImporter $importer): void
    {
        $importer->import($source->fetch(), $this->segments ?? ScripMasterImporter::DEFAULT_SEGMENTS);
    }
}
