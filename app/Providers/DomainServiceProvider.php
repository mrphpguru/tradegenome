<?php

namespace App\Providers;

use App\Domain\BrokerImport\Decryption\Contracts\ContractNoteDecryptor;
use App\Domain\BrokerImport\Decryption\PdftotextDecryptor;
use App\Domain\Evidence\Repositories\Contracts\EvidenceRepository;
use App\Domain\Evidence\Repositories\Eloquent\EloquentEvidenceRepository;
use App\Domain\Execution\Repositories\Contracts\ExecutionGroupRepository;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Repositories\Contracts\TradeLegRepository;
use App\Domain\Execution\Repositories\Eloquent\EloquentExecutionGroupRepository;
use App\Domain\Execution\Repositories\Eloquent\EloquentStrategyExecutionRepository;
use App\Domain\Execution\Repositories\Eloquent\EloquentTradeLegRepository;
use App\Domain\Journal\Repositories\Contracts\JournalEntryRepository;
use App\Domain\Journal\Repositories\Eloquent\EloquentJournalEntryRepository;
use App\Domain\Strategy\Repositories\Contracts\StrategyRepository;
use App\Domain\Strategy\Repositories\Contracts\StrategyVersionRepository;
use App\Domain\Strategy\Repositories\Eloquent\EloquentStrategyRepository;
use App\Domain\Strategy\Repositories\Eloquent\EloquentStrategyVersionRepository;
use App\Domain\Trades\Repositories\Contracts\TradeRepository;
use App\Domain\Trades\Repositories\Eloquent\EloquentTradeRepository;
use Illuminate\Support\ServiceProvider;

class DomainServiceProvider extends ServiceProvider
{
    /**
     * Repository contract → concrete implementation bindings.
     */
    public array $bindings = [
        // Legacy Trades module (still active until cutover)
        TradeRepository::class               => EloquentTradeRepository::class,
        JournalEntryRepository::class        => EloquentJournalEntryRepository::class,

        // New Strategy / Execution domains (Phase 3)
        StrategyRepository::class            => EloquentStrategyRepository::class,
        StrategyVersionRepository::class     => EloquentStrategyVersionRepository::class,
        StrategyExecutionRepository::class   => EloquentStrategyExecutionRepository::class,
        TradeLegRepository::class            => EloquentTradeLegRepository::class,
        ExecutionGroupRepository::class      => EloquentExecutionGroupRepository::class,

        // Evidence (Phase E-1)
        EvidenceRepository::class            => EloquentEvidenceRepository::class,
    ];

    public array $singletons = [
        //
    ];

    public function register(): void
    {
        // Config-driven constructor args, so it can't use the $bindings array.
        $this->app->bind(ContractNoteDecryptor::class, fn () => new PdftotextDecryptor(
            binaryPath: (string) config('broker_import.pdftotext_path'),
            timeoutSeconds: (int) config('broker_import.pdftotext_timeout'),
        ));
    }

    public function boot(): void
    {
        //
    }
}
