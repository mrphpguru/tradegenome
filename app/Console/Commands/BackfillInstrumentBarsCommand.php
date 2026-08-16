<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Enums\CandleClass;
use App\Domain\MarketData\Acquisition\Services\BarParityVerifier;
use App\Domain\MarketData\Acquisition\Services\MarketCandleBackfill;
use App\Domain\MarketData\Identity\Services\ReasonBIdentityRegistrar;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Backfills legacy `market_candles` onto canonical `instrument_bars`, then verifies the copy.
 *
 * This command NEVER makes `market_candles` read-only and NEVER switches a reader. Both tables
 * are live and readable when it finishes; cutover is a separate decision that needs this
 * command's report as its evidence.
 */
final class BackfillInstrumentBarsCommand extends Command
{
    protected $signature = 'market:backfill-bars
        {--as-of= : UTC cut (Y-m-d H:i:s). Legacy capture is still writing, so a run without a cut cannot be verified}
        {--dry-run : Classify and report; write nothing}
        {--register-identities : Register Reason-B identity for series that have facts but no instrument}';

    protected $description = 'Backfill market_candles into canonical instrument_bars with dual-read verification';

    /**
     * Series with historical facts but no canonical identity, approved for Reason-B registration
     * (owner decision 2026-08-05 #1, extended to the three index series on 2026-08-05).
     * Identity only — no collection policy is created for any of these.
     */
    private const REASON_B = [
        ['INDIAVIX', 'index', 'NSE', 'NSE_IDX', 'India VIX'],
        ['FINNIFTY', 'index', 'NSE', 'NSE_IDX', 'Nifty Financial Services'],
        ['MIDCPNIFTY', 'index', 'NSE', 'NSE_IDX', 'Nifty Midcap Select'],
        ['SENSEX', 'index', 'BSE', 'BSE_IDX', 'BSE Sensex'],
    ];

    public function handle(
        MarketCandleBackfill $backfill,
        BarParityVerifier $verifier,
        ReasonBIdentityRegistrar $registrar,
    ): int {
        $asOf = $this->option('as-of')
            ? CarbonImmutable::parse((string) $this->option('as-of'), 'UTC')
            : CarbonImmutable::now('UTC');
        $dryRun = (bool) $this->option('dry-run');

        $this->info('as-of cut (UTC): '.$asOf->format('Y-m-d H:i:s').($dryRun ? '   [DRY RUN]' : ''));

        if ($this->option('register-identities')) {
            $this->registerIdentities($registrar, $dryRun);
        }

        $plans = $backfill->plan($asOf);

        $this->newLine();
        $this->line('<comment>Classification</comment>');
        $this->table(
            ['instrument', 'seg', 'gran', 'source', 'contract', 'rows', 'class', 'tg_id', 'grade', 'reason'],
            array_map(fn ($p) => [
                $p->instrument, $p->segment, $p->granularity, $p->source, $p->contractExpiry ?: '—',
                number_format($p->rows), $p->class->value, $p->instrumentId ?? '—',
                $p->grade->name, $p->reason,
            ], $plans),
        );

        $byClass = [];
        foreach ($plans as $p) {
            $byClass[$p->class->value] = ($byClass[$p->class->value] ?? 0) + $p->rows;
        }
        foreach (CandleClass::cases() as $case) {
            $this->line(sprintf('  %-40s %s rows', $case->label(), number_format($byClass[$case->value] ?? 0)));
        }

        $results = $backfill->migrate($plans, $asOf, $dryRun);

        $this->newLine();
        $this->line('<comment>Migration</comment>');
        $migrated = 0;
        $conflicts = [];
        foreach ($results as $key => $result) {
            $migrated += $result->counts->fetched;
            $conflicts = array_merge($conflicts, $result->conflicts);
            $this->line(sprintf('  %-52s read %6s  inserted %6s  updated %6s  refused %4s',
                $key, number_format($result->counts->fetched), number_format($result->counts->inserted),
                number_format($result->counts->updated), count($result->conflicts)));
        }
        $this->line('  migrated total: '.number_format($migrated));

        if ($conflicts !== []) {
            $this->newLine();
            $this->error(sprintf('STOPPED — %d conflicting canonical instant(s) refused.', count($conflicts)));
            $this->line('  A conflict is two different claims about one instant. The writer refused both rather');
            $this->line('  than let write order decide. Resolving them needs an approved precedence rule.');
            $this->newLine();
            foreach (array_slice($conflicts, 0, 20) as $c) {
                $this->line('    '.$c->describe());
            }
            if (count($conflicts) > 20) {
                $this->line('    … '.(count($conflicts) - 20).' more');
            }

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->newLine();
            $this->warn('Dry run — nothing written, parity not verifiable.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('<comment>Dual-read verification (OHLCV parity, joined on ts_utc)</comment>');
        $failed = 0;
        foreach ($plans as $p) {
            if (! $p->isMigratable()) {
                continue;
            }
            $r = $verifier->verify($p->instrument, $p->segment, $p->granularity, $p->source,
                $p->contractExpiry, (int) $p->instrumentId, $asOf);

            $ok = $r['missing_in_canonical'] === 0
                && $r['value_mismatches'] === 0
                && $r['conflicting_instants'] === 0;
            $ok || $failed++;
            $this->line(sprintf('  %s %-44s legacy %6s → instants %6s (dup %4s, conflicting %3s)  canonical %6s  matched %6s  missing %3s  mismatched %3s',
                $ok ? '<info>PASS</info>' : '<error>FAIL</error>', $p->key(),
                number_format($r['legacy_rows']), number_format($r['legacy_instants']),
                number_format($r['duplicate_rows']), $r['conflicting_instants'],
                number_format($r['canonical_rows']),
                number_format($r['matched']), $r['missing_in_canonical'], $r['value_mismatches']));

            foreach ($r['samples'] as $s) {
                $this->line(sprintf('        %s %s legacy=%s canonical=%s', $s['ts_utc'], $s['field'], $s['legacy'], $s['canonical']));
            }
        }

        $this->newLine();
        $this->line($failed === 0
            ? '<info>Parity clean. market_candles remains writable and is still the production reader.</info>'
            : "<error>{$failed} series failed parity — do not consider cutover.</error>");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function registerIdentities(ReasonBIdentityRegistrar $registrar, bool $dryRun): void
    {
        $this->newLine();
        $this->line('<comment>Reason-B identity registration</comment> (identity only — no collection policy)');

        foreach (self::REASON_B as [$symbol, $assetClass, $exchange, $segment, $name]) {
            if ($dryRun) {
                $this->line("  would register {$symbol} ({$exchange}/{$segment})");

                continue;
            }

            $result = $registrar->register($symbol, $assetClass, $exchange, $segment, $name);
            $this->line(sprintf('  %-12s tg_id=%-5s %s', $symbol, $result['instrument']->id,
                $result['created'] ? '<info>registered</info>' : 'already present'));
        }
    }
}
