<?php

use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Trades\Models\Trade;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Http\Controllers\Admin\OperationsController;
use App\Http\Controllers\Admin\StrategyOsController;
use App\Http\Controllers\CockpitQuoteController;
use App\Http\Controllers\FuturesCurveController;
use App\Http\Controllers\FyersCallbackController;
use App\Http\Controllers\Internal\SentinelAccountController;
use App\Http\Controllers\Internal\SentinelAutoTradeController;
use App\Http\Controllers\Internal\SentinelCredentialController;
use App\Http\Controllers\Internal\SentinelTradeController;
use App\Http\Controllers\LiquidityChartController;
use App\Http\Controllers\PublicLab\LabCountController;
use App\Http\Controllers\PublicLab\LabPictureController;
use App\Http\Controllers\PublicLab\LabReplayController;
use App\Http\Controllers\PublicLab\LabSessionController;
use App\Http\Controllers\PublicLab\LabSitemapController;
use App\Http\Controllers\StructureChartController;
use App\Http\Middleware\CaptureFatalErrors;
use App\Http\Middleware\CountLabView;
use App\Livewire\Actions\Logout;
use App\Livewire\Admin\LabComments as LabCommentsReview;
use App\Livewire\Admin\LabCorrections;
use App\Livewire\Admin\LabRequests;
use App\Livewire\Admin\BuilderTradeStory;
use App\Livewire\Admin\StrategyBuilder as RuleBuilder;
use App\Livewire\Admin\LabStats;
use App\Livewire\Admin\LabWeekly;
use App\Livewire\Admin\MarketDataControlCenter;
use App\Livewire\Analyst\EvidenceCard;
use App\Livewire\Analyst\OptionsIntelligenceAnalyst;
use App\Livewire\Coach\StrategyCheck;
use App\Livewire\Labs\StrategyCompiler;
use App\Livewire\Market\Detail\MarketDetailPage;
use App\Livewire\Market\InstrumentCockpit;
use App\Livewire\Market\OiPatterns;
use App\Livewire\Market\OiReplay;
use App\Livewire\Market\OiResearch;
use App\Livewire\Market\OiTerminal;
use App\Livewire\Market\OiValidation;
use App\Livewire\Market\OptionChain;
use App\Livewire\Market\PriceTerminal;
use App\Livewire\Market\ReplayCursor;
use App\Livewire\PublicLab\FaceOff as PublicLabFaceOff;
use App\Livewire\PublicLab\InfoPage as PublicLabInfoPage;
use App\Livewire\PublicLab\LabHome as PublicLabHome;
use App\Livewire\PublicLab\LearnIndex;
use App\Livewire\PublicLab\LearnPage;
use App\Livewire\PublicLab\SessionWatch as PublicLabSessionWatch;
use App\Livewire\PublicLab\StrategyPage as PublicLabStrategyPage;
use App\Livewire\PublicLab\StrategyPictures as PublicLabStrategyPictures;
use App\Livewire\PublicLab\TradeStory as PublicLabTradeStory;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::redirect('/', '/admin/dashboard');  // the journal's front door is the sign-in page (guests) or the dashboard

// Sentinel trade ticket (Sentinel viewer server -> Laravel): shared-secret authed in the controller, bound to one
// journal account, CSRF-excepted in bootstrap/app.php (33_JOURNAL_TRADE_REVIEW.md §8).
Route::prefix('internal/sentinel')->group(function () {
    Route::get('/strategies', [SentinelTradeController::class, 'strategies']);
    Route::get('/trades/open', [SentinelTradeController::class, 'open']);
    Route::get('/trades/recent', [SentinelTradeController::class, 'recent']);  // TradeGenome Lens (doc 97)
    Route::post('/trades', [SentinelTradeController::class, 'store']);
    Route::post('/trades/{execution}/fills', [SentinelTradeController::class, 'fill'])->whereNumber('execution');
    Route::post('/trades/{execution}/note', [SentinelTradeController::class, 'note'])->whereNumber('execution');
    Route::post('/trades/sync', [SentinelTradeController::class, 'sync']);
    // the setup behind a real trade, and real results per setup / wallet (66_TRADE_SETUP_TAG.md)
    Route::post('/trades/tag', [SentinelTradeController::class, 'tag']);
    Route::get('/trades/untagged', [SentinelTradeController::class, 'untagged']);
    Route::get('/analytics/setups', [SentinelTradeController::class, 'setupOutcomes']);
    // the broker's wallets and their entries, for the trading-account ledger (docs/ACC-1_ACCOUNT_LEDGER.md)
    Route::post('/account/sync', [SentinelAccountController::class, 'sync']);
    Route::get('/account/summary', [SentinelAccountController::class, 'summary']);  // TradeGenome Lens (doc 97)
    // the auto trade settings in force, read-only (98_AUTO_TRADE_CONTROL_PANEL.md)
    Route::get('/auto-trade/settings', [SentinelAutoTradeController::class, 'settings']);
    Route::get('/auto-trade/changes', [SentinelAutoTradeController::class, 'changes']);  // the Telegram line + Undo
    Route::post('/auto-trade/changes/cancel', [SentinelAutoTradeController::class, 'cancel']);
    Route::post('/auto-trade/stop', [SentinelAutoTradeController::class, 'stop']);  // /stop: it can only stop
    Route::post('/auto-trade/lease', [SentinelAutoTradeController::class, 'lease']);  // the single-runner heartbeat (doc 99 §4)
    // an API key kept in TradeGenome, for Sentinel on this machine only (docs/api-work/19_BROKER_CONNECTIONS.md)
    Route::get('/credentials/{slot}', [SentinelCredentialController::class, 'show'])->where('slot', '[a-z0-9_]+');
});

// Fyers OAuth redirect target (the app's registered redirect_uri). Unauthenticated by necessity —
// an OAuth redirect cannot assume an app session, and bouncing to login would discard the code.
Route::get('/api/fyers/callback', FyersCallbackController::class)->name('fyers.callback');

Route::middleware('auth')->prefix('admin')->group(function () {
    Route::redirect('/', '/admin/dashboard');

    Route::view('/dashboard', 'dashboard')
        ->middleware('verified')
        ->name('dashboard');

    // Trader Operating System — preview (product-experience validation; sample data only)
    Route::view('/trader-os', 'admin.trader-os.index')
        ->middleware('verified')
        ->name('trader-os');

    // Strategy Compiler (Labs) — MVP-001 validation slice (read-only; no persistence).
    // Removable together with app/Domain/StrategyCompiler/Slice/ once the production
    // Strategy Factory exists.
    Route::get('/labs/strategy-compiler', StrategyCompiler::class)
        ->middleware('verified')
        ->name('labs.strategy-compiler');

    // Strategy OS — AI-first front door (Sprint 001: static experience only).
    Route::get('/strategy-os', StrategyOsController::class)
        ->middleware('verified')
        ->name('strategy-os');

    Route::view('/workspace', 'admin.workspace.index')
        ->middleware('verified')
        ->name('workspace');

    Route::view('/profile', 'profile')
        ->name('profile');

    // Legacy Trades flow — kept until Phase 5 cutover
    Route::middleware('verified')->prefix('trades')->name('trades.')->group(function () {
        Route::view('/', 'admin.trades.index')->name('index');
        Route::view('/create', 'admin.trades.create')->name('create');

        Route::get('/{trade}', fn (Trade $trade) => view('admin.trades.show', ['trade' => $trade]))
            ->can('view', 'trade')
            ->name('show');
    });

    // Strategy module
    Route::middleware('verified')->prefix('strategies')->name('strategies.')->group(function () {
        Route::view('/', 'admin.strategies.index')->name('index');
        Route::view('/create', 'admin.strategies.create')->name('create');

        Route::get('/{strategy}', fn (Strategy $strategy) => view('admin.strategies.show', ['strategy' => $strategy]))
            ->can('view', 'strategy')
            ->name('show');
    });

    // Execution module (the new lifecycle)
    Route::middleware('verified')->prefix('executions')->name('executions.')->group(function () {
        Route::view('/', 'admin.executions.index')->name('index');
        Route::view('/create', 'admin.executions.create')->name('create');
        Route::view('/log', 'admin.executions.log')->name('log');

        Route::get('/{execution}', fn (StrategyExecution $execution) => view('admin.executions.show', ['execution' => $execution]))
            ->can('view', 'execution')
            ->name('show');

        Route::get('/{execution}/review', fn (StrategyExecution $execution) => view('admin.executions.review', ['execution' => $execution]))
            ->can('view', 'execution')
            ->name('review');
    });

    // Evidence file streaming (private storage — gated by EvidencePolicy)
    Route::middleware('verified')->get('/evidence/{evidence}/file', function (ExecutionEvidence $evidence) {
        abort_unless(Storage::disk($evidence->disk)->exists($evidence->path), 404);

        return Storage::disk($evidence->disk)->response(
            $evidence->path,
            $evidence->original_name,
            ['Content-Type' => $evidence->mime_type],
        );
    })
        ->can('view', 'evidence')
        ->name('evidence.file');

    // Broker import workflow (Phase IMP-1)
    Route::middleware('verified')->prefix('broker-import')->name('broker-import.')->group(function () {
        Route::view('/', 'admin.broker-import.index')->name('index');
    });

    // Trading accounts: what was brought in, the balance, the journey month by month (ACC-1)
    Route::view('/account', 'admin.account.index')
        ->middleware('verified')
        ->name('account');

    // Broker connections: every API key in one place, write-only, with its status (docs/api-work/19)
    Route::view('/connections', 'admin.connections.index')
        ->middleware('verified')
        ->name('connections');

    // Auto trade control panel: modes, Default and per-strategy rules, limits, change wait, history (doc 98)
    Route::view('/auto-trade', 'admin.auto-trade.index')
        ->middleware('verified')
        ->name('auto-trade');

    // Today cockpit (Phase DL-1 — daily operating loop)
    Route::view('/today', 'admin.today.index')
        ->middleware('verified')
        ->name('today');

    // Live market watch (KN-2 — live Kotak quotes)
    Route::view('/markets', 'admin.markets.index')
        ->middleware('verified')
        ->name('markets');

    // Options Intelligence Analyst (OIA R1 — the first AI employee; replay of a real session)
    Route::get('/analyst', OptionsIntelligenceAnalyst::class)
        ->middleware('verified')
        ->name('analyst');

    // Advanced Option Chain (classic CE|Strike|PE grid over the captured warehouse; live + historical)
    Route::get('/option-chain', OptionChain::class)
        ->middleware('verified')
        ->name('option-chain');

    // Replay cursor — the Market Time foundation's first user-visible surface. Deliberately plain;
    // it proves one UTC cursor drives every read, and is not the eventual replay product UI.
    Route::get('/replay', ReplayCursor::class)
        ->middleware('verified')
        ->name('replay');

    // The Evidence Card — one strike, one question, six lines of evidence, the trader decides.
    // docs/option-chain-int-analyst/EVIDENCE_CARD.md
    Route::get('/evidence', EvidenceCard::class)
        ->middleware('verified')
        ->name('evidence');

    // Market Detail (docs/market/MARKET_PAGE_SPEC.md) - the per-instrument workspace and frozen UI contract.
    Route::get('/markets/{symbol}', MarketDetailPage::class)
        ->middleware('verified')
        ->name('markets.detail');

    // DIAGNOSTIC (2026-07-21) — cockpit reachable solely to reproduce its bare 500s under live
    // market load. CaptureFatalErrors logs fatals the exception handler never sees.
    Route::get('/markets/{instrument}/cockpit', InstrumentCockpit::class)
        ->middleware(['verified', CaptureFatalErrors::class])
        ->name('markets.cockpit');

    // Market Cockpit (MC-1 — price + breadth + PCR for the watch set)
    Route::view('/cockpit', 'admin.cockpit.index')
        ->middleware('verified')
        ->name('cockpit');

    // Trader's Cockpit (MK-1A demo — hardcoded Blade, no Livewire)
    Route::view('/trader-cockpit', 'admin.trader-cockpit.index')
        ->middleware('verified')
        ->name('trader-cockpit');

    // Liquidity-on-chart feed (JSON: recent candles + curated LE levels) for the cockpit modal.
    Route::get('/trader-cockpit/liquidity/{symbol}', LiquidityChartController::class)
        ->middleware('verified')
        ->name('trader-cockpit.liquidity');

    // Live spot/future quote feed (JSON) polled by the cockpit header.
    Route::get('/trader-cockpit/quote/{symbol}', CockpitQuoteController::class)
        ->middleware('verified')
        ->name('trader-cockpit.quote');

    // Futures-curve feed (JSON: all upcoming contracts + basis) for the cockpit header panel.
    Route::get('/trader-cockpit/futures/{symbol}', FuturesCurveController::class)
        ->middleware('verified')
        ->name('trader-cockpit.futures');

    // Option History (MD-2 — PCR + max-pain over the EOD option-chain archive)
    Route::view('/option-history', 'admin.option-history.index')
        ->middleware('verified')
        ->name('option-history');

    // Capture Health (MD-2 — live monitor of the forward option-chain capture)
    Route::view('/capture-status', 'admin.capture-status.index')
        ->middleware('verified')
        ->name('capture-status');

    // Market Data Operations Center — status-at-a-glance landing + per-surface monitors.
    Route::view('/market-data', 'admin.market-data.index')
        ->middleware('verified')
        ->name('market-data.ops');
    Route::view('/market-data/candles', 'admin.market-data.candles')
        ->middleware('verified')
        ->name('market-data.candles');
    Route::view('/market-data/feed', 'admin.market-data.feed')
        ->middleware('verified')
        ->name('market-data.feed');
    Route::view('/market-data/scheduler', 'admin.market-data.scheduler')
        ->middleware('verified')
        ->name('market-data.scheduler');
    Route::view('/market-data/quality', 'admin.market-data.quality')
        ->middleware('verified')
        ->name('market-data.quality');

    // Data Explorer (warehouse inspection — raw "what we are saving", filterable)
    Route::view('/data/captures', 'admin.data.captures')
        ->middleware('verified')
        ->name('data.captures');
    Route::view('/data/candles', 'admin.data.candles')
        ->middleware('verified')
        ->name('data.candles');

    // OI Terminal (MD-3 — institutional OI-migration dark terminal, full-page Livewire)
    Route::get('/terminal', OiTerminal::class)
        ->middleware('verified')
        ->name('oi-terminal');

    // Price Terminal (MD-4 — Bloomberg-style candlestick terminal over SmartAPI historical)
    Route::get('/terminal/price', PriceTerminal::class)
        ->middleware('verified')
        ->name('price-terminal');

    // OI Replay (MD-3 Phase 4 — scrub a past session, reconstructed from stored captures)
    Route::get('/terminal/replay', OiReplay::class)
        ->middleware('verified')
        ->name('oi-terminal.replay');

    // Commentary Accuracy (MD-3 Phase 4B — validate signals vs realized session move)
    Route::get('/terminal/validation', OiValidation::class)
        ->middleware('verified')
        ->name('oi-terminal.validation');

    // Pattern Library (MD-3 Phase 4C — validated OI patterns + outcome statistics)
    Route::get('/terminal/patterns', OiPatterns::class)
        ->middleware('verified')
        ->name('oi-terminal.patterns');

    // Research Scorecard (MD-3 Phase 4D — TradeGenome's own intelligence report card)
    Route::get('/terminal/research', OiResearch::class)
        ->middleware('verified')
        ->name('oi-terminal.research');

    // Portfolio Calendar (Phase CAL-1A)
    Route::view('/calendar', 'admin.calendar.index')
        ->middleware('verified')
        ->name('calendar');

    // Strategy Lab (Pillar 3 — Mode-A operator surface). Step 1: Home. Step 2: Detail.
    Route::view('/lab', 'admin.lab.index')
        ->middleware('verified')
        ->name('lab.home');
    // The short-vs-long chooser — Quick build (sequence canvas) or Guided setup (wizard).
    Route::view('/lab/strategies/create', 'admin.lab.create')
        ->middleware('verified')
        ->name('lab.create');
    Route::view('/lab/strategies/new', 'admin.lab.wizard')
        ->middleware('verified')
        ->name('lab.wizard');
    Route::view('/lab/strategies/playbook', 'admin.lab.playbook')
        ->middleware('verified')
        ->name('lab.playbook');
    Route::view('/lab/strategies/build', 'admin.lab.build')
        ->middleware('verified')
        ->name('lab.build');
    Route::get('/lab/strategies/{strategy}', fn (StrategyDefinition $strategy) => view('admin.lab.detail', ['strategy' => $strategy]))
        ->middleware('verified')
        ->name('lab.strategy');

    // Strategy Library (Strategy Factory) — curated, cloneable catalog on top of the Lab.
    // docs/strategy-lab/strategy-factory/. Read-only (P1); Clone bridge lands in P2.
    Route::view('/library', 'admin.library.index')
        ->middleware('verified')
        ->name('library.home');
    Route::get('/library/{strategy}', fn (StrategyDefinition $strategy) => view('admin.library.detail', ['strategy' => $strategy]))
        ->middleware('verified')
        ->name('library.strategy');
    // Learning-assets admin (Strategy Library V2) — super-admin only; everyone else just views them.
    Route::get('/library/{strategy}/learn/manage', fn (StrategyDefinition $strategy) => view('admin.library.manage', ['strategy' => $strategy]))
        ->middleware(['verified', 'super-admin'])
        ->name('library.manage');

    // System / super-admin area — global reference data (NOT user-scoped).
    Route::middleware('super-admin')->prefix('system')->name('system.')->group(function () {
        Route::view('/instruments', 'admin.system.instruments')->name('instruments');

        // Market Data Control Center (docs/api-work/MARKET_DATA_CONTROL_CENTER.md) — slice A,
        // read-only. Supersedes the instrument-master list as the operational surface; the old
        // browser stays until slice B moves its controls here.
        Route::get('/market-data', MarketDataControlCenter::class)->name('market-data');

        // public Truth Lab comments: the owner's review (doc 111 §3.2)
        Route::get('/lab-comments', LabCommentsReview::class)->name('lab-comments');
        Route::get('/lab-weekly', LabWeekly::class)->name('lab-weekly');
        Route::get('/lab-requests', LabRequests::class)->name('lab-requests');
        Route::get('/strategy-builder', RuleBuilder::class)->name('strategy-builder');
        Route::get('/strategy-search/{draft}', \App\Livewire\Admin\BetterVersion::class)->whereNumber('draft')->name('strategy-search');
        Route::get('/strategy-builder/story/{version}/{conf}', BuilderTradeStory::class)->whereNumber(['version', 'conf'])->name('builder-story');
        Route::get('/lab-stats', LabStats::class)->name('lab-stats');
        Route::get('/lab-corrections', LabCorrections::class)->name('lab-corrections');
    });

    // SMC Structure — Validation Lab (docs/smc-engine-clasic/27). Super-admin dev tool.
    Route::middleware('super-admin')->group(function () {
        Route::view('/structure/validate', 'admin.structure.validate')->name('structure.validate');
        Route::view('/structure/compare', 'admin.structure.compare')->name('structure.compare');
        Route::get('/structure/data/{symbol}/{timeframe}', StructureChartController::class)->name('structure.data');
    });

    // Operations reference — every project command (purpose · risk · harm · schedule). Super-admin dev tool.
    Route::middleware('super-admin')->get('/operations', OperationsController::class)->name('operations');

    // Strategy Check — "is my strategy valid right now?" (evaluates the trader's own rules vs latest facts).
    Route::middleware('super-admin')->get('/coach', StrategyCheck::class)->name('coach');

    // Execution Groups module
    Route::middleware('verified')->prefix('groups')->name('groups.')->group(function () {
        Route::get('/{group}', fn (ExecutionGroup $group) => view('admin.groups.show', ['group' => $group]))
            ->can('view', 'group')
            ->name('show');
    });
});

Route::post('/logout', function (Logout $logout) {
    $logout();

    return redirect('/');
})->middleware('auth')->name('logout');

require __DIR__.'/auth.php';

// Public strategy lab (doc 111): education only, read from Sentinel's published files; no sign-in. Page reads get a
// wide per-address limit (many Indian mobile phones share one address); visitors' writes go through Livewire and are
// limited per visitor and per address in Livewire/PublicLab/Concerns/LimitsVisitorWrites.
Route::get('/robots.txt', fn () => response("User-agent: *\nDisallow: /admin/\nDisallow: /livewire/\nDisallow: /lab/count\n\nSitemap: ".url('/sitemap.xml')."\n", 200, ['Content-Type' => 'text/plain']))->name('publiclab.robots');
Route::get('/sitemap.xml', LabSitemapController::class)->middleware('throttle:60,1')->name('publiclab.sitemap');
Route::prefix('lab')->name('publiclab.')->middleware(['throttle:600,1', CountLabView::class])->group(function () {
    Route::post('/count', LabCountController::class)->middleware('throttle:60,1')->name('count');
    Route::get('/', PublicLabHome::class)->name('home');
    Route::get('/about/{page}', PublicLabInfoPage::class)->whereIn('page', ['privacy', 'terms', 'contact'])->name('info');
    Route::get('/img/{market}/{id}/{file}', LabPictureController::class)->where('file', '[a-z0-9_-]+\.webp')->name('picture');
    Route::get('/cover/{market}/{id}/{size}', [LabPictureController::class, 'cover'])->whereIn('size', ['og', 'thumb', 'crowd'])->name('cover');
    Route::get('/face-off', PublicLabFaceOff::class)->name('faceoff');
    Route::get('/learn', LearnIndex::class)->name('learn.index');
    Route::get('/learn/{slug}', LearnPage::class)->where('slug', '[a-z0-9-]{1,40}')->name('learn');
    Route::get('/learn/{slug}/{file}', [LabPictureController::class, 'concept'])->where(['slug' => '[a-z0-9-]{1,40}', 'file' => '[a-z0-9._-]{1,60}\.webp'])->name('concept.picture');
    Route::get('/weekly/{week}.jpg', [LabPictureController::class, 'weekly'])->where('week', '[0-9]{4}-W[0-9]{2}')->name('weekly');
    Route::get('/{market}/{id}/pictures', PublicLabStrategyPictures::class)->name('pictures');
    Route::get('/session-data/{market}/{id}/{date}', LabSessionController::class)->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('session.data');
    Route::get('/{market}/{id}/session/{date?}', PublicLabSessionWatch::class)->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('session');
    Route::get('/replay/{market}/{id}/{entryMs}', LabReplayController::class)
        ->whereNumber('entryMs')->name('replay');
    Route::get('/{market}/{id}', PublicLabStrategyPage::class)->name('strategy');
    Route::get('/{market}/{id}/trade/{entryMs}', PublicLabTradeStory::class)->whereNumber('entryMs')->name('trade');
});
