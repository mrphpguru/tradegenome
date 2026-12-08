<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Switch an options product's "Also store quarterly / monthly · ATM ±N" (the Control Center's switches, owner 8 Dec 2026)
 * from the command line — same selector, same audit row (policy_changes) as the page. Used to switch NIFTY on.
 *
 *   php artisan market:option-extras NIFTY --quarterly=20 --monthly=20 --reason="…"   (0 = off)
 */
class OptionExtrasCommand extends Command
{
    protected $signature = 'market:option-extras {name} {--quarterly= : ATM band, 0 = off} {--monthly= : ATM band, 0 = off}
        {--reason= : Recorded in policy_changes} {--user=1 : applied_by}';

    protected $description = 'Turn an options product\'s "Also store quarterly / monthly" on or off (audited)';

    public function handle(): int
    {
        $name = strtoupper((string) $this->argument('name'));
        $row = DB::table('collection_policies')->where('fact_type', 'option_chain')->get()
            ->first(fn ($p) => strtoupper((string) ((json_decode((string) $p->selector, true) ?: [])['capture']['name'] ?? '')) === $name);
        if ($row === null) {
            $this->error("No option-chain policy for {$name}.");

            return self::FAILURE;
        }
        $before = json_decode((string) $row->selector, true) ?: [];
        $after = $before;
        foreach (['quarterly', 'monthly'] as $k) {
            $v = $this->option($k);
            if ($v !== null) {
                $after['capture'][$k] = ['on' => (int) $v > 0, 'atm_band' => max(1, (int) $v ?: 20)];
            }
        }
        if ($after === $before) {
            $this->info('Nothing to change.');

            return self::SUCCESS;
        }
        DB::transaction(function () use ($row, $before, $after, $name) {
            DB::table('collection_policies')->where('id', $row->id)->update(['selector' => json_encode($after), 'updated_at' => now()]);
            $bits = collect(['quarterly', 'monthly'])->map(fn ($k) => ucfirst($k).' '.(($after['capture'][$k]['on'] ?? false) ? 'ATM±'.$after['capture'][$k]['atm_band'] : 'off'))->implode(' · ');
            DB::table('policy_changes')->insert([
                'scope_type' => $row->scope_type, 'scope_id' => $row->scope_id,
                'summary' => "{$name} Options: also store {$bits}",
                'before' => json_encode([$before]), 'after' => json_encode([$after]), 'rows_before' => 0, 'rows_after' => 0,
                'warnings' => json_encode([]), 'reason' => $this->option('reason'), 'applied_by' => (int) $this->option('user'),
                'applied_at' => now('UTC'), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $this->info("{$name}: ".json_encode(['quarterly' => $after['capture']['quarterly'] ?? null, 'monthly' => $after['capture']['monthly'] ?? null]));

        return self::SUCCESS;
    }
}
