<?php

namespace App\Domain\MarketData\ControlCenter;

use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Product;
use App\Domain\MarketData\Identity\Models\Underlying;
use Illuminate\Support\Facades\DB;

/**
 * Onboard / enable / disable markets at asset level without deleting identities or facts.
 *
 * OFF → all collection_policies for that asset's products become is_active=false.
 * Instruments and historical facts are never deleted or cascade-deactivated here.
 */
final class MarketUniverseService
{
    public function __construct(
        private readonly ActiveCollectionCatalog $catalog,
    ) {}

    /**
     * Ensure OPT (+ optional FUT) product and option_chain policy exist for a capture spec.
     * Does not invent instruments for the whole broker master — only product + policy rows.
     *
     * @param  array<string, mixed>  $captureSpec  shape from config marketdata.capture.underlyings
     * @return array{asset_id: int, product_id: int, policy_created: bool, enabled: bool}
     */
    public function ensureOptionMarket(array $captureSpec, bool $enabled = true): array
    {
        $name = strtoupper((string) ($captureSpec['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('capture spec requires name');
        }

        $opt = (string) ($captureSpec['opt'] ?? '');
        [$venueCode, $scheduleCode, $assetClass] = $this->mapOptSegment($opt, $name);

        $venue = Exchange::query()->firstOrCreate(
            ['code' => $venueCode],
            [
                'name' => $venueCode,
                'country' => 'IN',
                'timezone' => 'Asia/Kolkata',
                'currency' => 'INR',
                'market_group' => 'india',
                'is_active' => true,
            ],
        );

        $schedule = ExchangeSegment::query()->firstOrCreate(
            ['code' => $scheduleCode],
            [
                'exchange_id' => $venue->id,
                'name' => $scheduleCode,
                'kind' => 'derivatives',
                'session_open' => '09:15',
                'session_close' => $venueCode === 'MCX' ? '23:30' : '15:30',
                'is_active' => true,
            ],
        );

        $asset = Underlying::query()->firstOrCreate(
            ['symbol' => $name, 'asset_class' => $assetClass],
            ['name' => $name, 'is_active' => true],
        );

        $product = Product::query()->firstOrNew([
            'exchange_id' => $venue->id,
            'code' => $name.'_OPT',
        ]);
        $product->fill([
            'underlying_id' => $asset->id,
            'exchange_segment_id' => $schedule->id,
            'name' => $name.' Options',
            'kind' => 'option',
            'quote_currency' => 'INR',
            'settlement' => 'cash',
            'expiry_rule' => 'mixed',
            'is_active' => true,
        ])->save();

        $key = [
            'scope_type' => 'product',
            'scope_id' => $product->id,
            'fact_type' => ActiveCollectionCatalog::FACT_OPTION_CHAIN,
            'granularity' => null,
        ];

        $exists = DB::table('collection_policies')->where($key)->exists();
        if (! $exists) {
            DB::table('collection_policies')->insert($key + [
                'selector' => json_encode(['capture' => $this->normalizeCaptureSpec($captureSpec)]),
                'cadence_seconds' => (int) config('marketdata.capture.cadence_minutes', 1) * 60,
                'history_depth_days' => null,
                'retention_days' => null,
                'provider_precedence' => json_encode(['kotak', 'smartapi', 'fyers']),
                'is_prospective_only' => true,
                'is_active' => $enabled,
                'live_enabled' => true,
                'backfill_enabled' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            // Refresh capture selector metadata without flipping an operator's active flag.
            DB::table('collection_policies')->where($key)->update([
                'selector' => json_encode(['capture' => $this->normalizeCaptureSpec($captureSpec)]),
                'updated_at' => now(),
            ]);
        }

        $policy = DB::table('collection_policies')->where($key)->first();

        return [
            'asset_id' => $asset->id,
            'product_id' => $product->id,
            'policy_created' => ! $exists,
            'enabled' => (bool) ($policy->is_active ?? false),
        ];
    }

    /**
     * Enable or disable ALL collection policies for every product of this asset.
     * Never deletes instruments, maps, or facts.
     *
     * Direct flag update (not propose gates): market OFF must always stop collection even when
     * facts are prospective-only — typed confirmation is for per-fact UI toggles, not the master switch.
     */
    public function setMarketCollecting(int $assetId, bool $enabled, int $userId, ?string $reason = null): int
    {
        $productIds = Product::query()->where('underlying_id', $assetId)->pluck('id');
        $changes = 0;

        foreach ($productIds as $productId) {
            $before = DB::table('collection_policies')
                ->where('scope_type', 'product')
                ->where('scope_id', $productId)
                ->get()
                ->map(fn ($r) => (array) $r)
                ->all();

            if ($before === []) {
                continue;
            }

            $affected = DB::table('collection_policies')
                ->where('scope_type', 'product')
                ->where('scope_id', $productId)
                ->update([
                    'is_active' => $enabled,
                    'live_enabled' => $enabled,
                    'updated_at' => now(),
                ]);

            if ($affected === 0) {
                continue;
            }

            $after = DB::table('collection_policies')
                ->where('scope_type', 'product')
                ->where('scope_id', $productId)
                ->get()
                ->map(fn ($r) => (array) $r)
                ->all();

            DB::table('policy_changes')->insert([
                'scope_type' => 'product',
                'scope_id' => $productId,
                'summary' => $enabled ? 'Market collection ON' : 'Market collection OFF',
                'before' => json_encode($before),
                'after' => json_encode($after),
                'rows_before' => 0,
                'rows_after' => 0,
                'warnings' => null,
                'reason' => $reason,
                'applied_by' => $userId,
                'applied_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $changes += $affected;
        }

        return $changes;
    }

    /**
     * Seed option_chain policies from config underlyings. Idempotent.
     * Sessions listed in $activeSessions get is_active=true; others onboarded OFF.
     *
     * @param  list<string>  $activeSessions
     * @return array{created: int, updated: int, enabled: int, disabled: int}
     */
    public function seedFromCaptureConfig(array $activeSessions = ['nifty', 'nse', 'nse_sa', 'mcx']): array
    {
        $counts = ['created' => 0, 'updated' => 0, 'enabled' => 0, 'disabled' => 0];

        foreach ((array) config('marketdata.capture.underlyings', []) as $spec) {
            $enabled = in_array($spec['session'] ?? '', $activeSessions, true);
            $result = $this->ensureOptionMarket($spec, $enabled);
            $result['policy_created'] ? $counts['created']++ : $counts['updated']++;
            $enabled ? $counts['enabled']++ : $counts['disabled']++;

            // Align active flag when re-seeding (operator can still toggle later via UI).
            DB::table('collection_policies')
                ->where('scope_type', 'product')
                ->where('scope_id', $result['product_id'])
                ->where('fact_type', ActiveCollectionCatalog::FACT_OPTION_CHAIN)
                ->update([
                    'is_active' => $enabled,
                    'live_enabled' => $enabled,
                    'updated_at' => now(),
                ]);
        }

        return $counts;
    }

    /** @return array{0: string, 1: string, 2: string} venue, schedule code, asset_class */
    private function mapOptSegment(string $opt, string $name): array
    {
        return match (strtolower($opt)) {
            'nse_fo' => ['NSE', 'NSE_FO', str_contains($name, 'NIFTY') || $name === 'SENSEX' ? 'index' : 'equity'],
            'bse_fo' => ['BSE', 'BSE_FO', 'index'],
            'mcx_fo' => ['MCX', 'MCX_FO', 'commodity'],
            default => throw new \InvalidArgumentException("Unknown option segment [{$opt}]"),
        };
    }

    /** @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function normalizeCaptureSpec(array $spec): array
    {
        return [
            'name' => strtoupper((string) $spec['name']),
            'opt' => $spec['opt'] ?? null,
            'fut' => $spec['fut'] ?? null,
            'session' => $spec['session'] ?? null,
            'expiry_count' => $spec['expiry_count'] ?? 1,
            'expiry_mode' => $spec['expiry_mode'] ?? 'next',
            'strike_mode' => $spec['strike_mode'] ?? null,
            'atm_band' => $spec['atm_band'] ?? null,
            'expiries' => $spec['expiries'] ?? [],
            'current_month' => $spec['current_month'] ?? false,
            'expiry_scopes' => $spec['expiry_scopes'] ?? [],
            // "Also store quarterly / monthly" (8 Dec 2026) travel with the spec; absent = off
            'quarterly' => $spec['quarterly'] ?? ['on' => false, 'atm_band' => 20],
            'monthly' => $spec['monthly'] ?? ['on' => false, 'atm_band' => 20],
        ];
    }
}
