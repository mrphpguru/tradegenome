<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Illuminate\Support\Facades\File;

/** Writes published files in the shape of contracts/public_lab.schema.json (v1–v3) to a temp folder the site reads. */
trait LabFixtures
{
    protected string $labDir;

    protected function publishLab(array $override = []): void
    {
        $this->labDir = sys_get_temp_dir().'/lab-'.uniqid();
        $tag = fn (string $venue) => [
            'label' => $venue === 'nse' ? 'NSE data · shown 30+ days late (SEBI education rule) · education only' : 'Paper trade · shown 1 day late · education only',
            'lag_days' => $venue === 'nse' ? 30 : 1,
            'rule_link' => $venue === 'nse' ? 'https://www.sebi.gov.in/legal/circulars/may-2026/norms-for-sharing-and-usage-of-price-data-for-educational-purposes_101293.html' : null,
            'disclaimer' => 'Educational record of past tests. Not investment advice. Past results do not predict future results. Fees and slippage as stated.',
        ];
        $bt = ['trades' => 48, 'wins' => 20, 'win_pct' => 41.7, 'net_r' => 22.04, 'net_pts' => 310.5, 'worst_losing_streak' => 6, 'fees_included' => true];
        $trades = [
            ['entry_ms' => 1764900000000, 'exit_ms' => 1764903600000, 'side' => 'short', 'entry' => '4210.5', 'stop' => '4218', 'target' => '4190', 'exit' => '4190', 'result' => 'win', 'r' => 2.1, 'replay' => 'replay/asiafvg__gold__1764900000000.json'],
            ['entry_ms' => 1764990000000, 'exit_ms' => 1764993600000, 'side' => 'long', 'entry' => '4200', 'stop' => '4192', 'target' => '4220', 'exit' => '4192', 'result' => 'loss', 'r' => -1.0, 'replay' => null],
        ];
        $gold = array_replace([
            'kind' => 'strategy', 'v' => 3, 'published_ms' => 1765000000000, 'id' => 'asiafvg', 'version' => '0.1',
            'name' => 'Asia sweep FVG 5M', 'idea' => 'The Asia box is swept, then price shifts back and leaves a gap.', 'timeframe' => '5M', 'status' => 'paper',
            'market' => ['key' => 'gold', 'name' => 'Gold', 'venue' => 'coindcx'],
            'source' => ['title' => 'Gold Asian Session Strategy 2026', 'url' => 'https://youtube.com/watch?v=abc'],
            'rules' => [['part' => 'setup', 'text' => 'Mark the Asia box high and low.', 'at' => '2:05'], ['part' => 'entry', 'text' => 'Limit order at the fair value gap after the sweep.'],
                ['part' => 'stop', 'text' => 'Stop 1 point beyond the sweep wick.'], ['part' => 'target', 'text' => 'Target the other side of the box, about 2 R.'],
                ['part' => 'exit', 'text' => 'Out at the stop, the target or 16:00 London.'], ['part' => 'risk', 'text' => '1 R a trade, one trade a day.'], ['part' => 'costs', 'text' => 'Fees 0.05 % a side, slippage 0.1 point.']],
            'gallery' => [['part' => 'entry', 'caption' => 'Entry: the first close below the box, 7 Oct 2026.', 'entry_ms' => 1760000000000, 'at_ms' => 1760000300000, 'result' => 'win',
                'light' => 'gallery/asiafvg__gold/1-light.webp', 'dark' => 'gallery/asiafvg__gold/1-dark.webp', 'w' => 1200, 'h' => 675],
                ['part' => 'stop', 'caption' => 'Stopped out one point past the wick.', 'entry_ms' => 1764990000000, 'at_ms' => 1764990600000, 'result' => 'loss', 'pair' => 'loss',
                    'rule_text' => 'Stop 1 point beyond the sweep wick, never moved further away.', 'light' => 'gallery/asiafvg__gold/3-light.webp', 'dark' => 'gallery/asiafvg__gold/3-dark.webp'],
                ['part' => 'exit', 'caption' => 'Out at the target.', 'entry_ms' => 1760000000000, 'at_ms' => 1760003600000, 'result' => 'win', 'pair' => 'win',
                    'light' => 'gallery/asiafvg__gold/2-light.webp', 'dark' => 'gallery/asiafvg__gold/2-dark.webp']],
            'cover' => ['og' => 'cover/asiafvg__gold.jpg', 'crowd' => 'cover/asiafvg__gold-crowd.jpg', 'thumb' => 'cover/asiafvg__gold-thumb.webp', 'w' => 1200, 'h' => 630, 'thumb_w' => 480, 'thumb_h' => 252],
            'what_if' => ['start' => 100000, 'label' => 'Past test, not a forecast.', 'choices' => [['risk_pct' => 0.5, 'end' => 111500, 'max_drawdown_pct' => 3.1], ['risk_pct' => 1.0, 'end' => 124000, 'max_drawdown_pct' => 6.0], ['risk_pct' => 2.0, 'end' => 151200, 'max_drawdown_pct' => 11.8, 'worst_month' => ['month' => 'Mar 2026', 'change_pct' => -7.4]]]],
            'risk' => ['trades' => 48, 'stop_pts' => 4.5, 'stop_pct' => 0.112, 'fee_share_pct' => 8.4, 'stop_hit_pct' => 54.2, 'stop_hits' => 26, 'exits_known' => 48,
                'losing_run' => 7, 'losing_run_r' => -7.6, 'drawdown' => ['r' => -9.3, 'trades' => 12, 'back_after' => 9, 'recovered' => true],
                'avg_win_r' => 2.41, 'avg_loss_r' => -1.07, 'worst_r' => -1.3],
            'why' => ['unit' => 'R', 'trades' => 48, 'net' => 22.0,
                'text' => 'Over 48 trades the backtest gained +22.0 R after fees. The 5 largest wins add up to +14.0 R; the other 43 trades +8.0 R.',
                'top' => ['label' => 'The 5 largest wins', 'trades' => 5, 'net' => 14.0, 'rest_label' => 'The other 43 trades', 'rest_net' => 8.0],
                'groups' => [
                    ['id' => 'side', 'title' => 'Long and short', 'rows' => [['label' => 'Long', 'trades' => 30, 'net' => 18.5, 'win_pct' => 46.7, 'small' => false], ['label' => 'Short', 'trades' => 18, 'net' => 3.5, 'win_pct' => 38.9, 'small' => false]]],
                    ['id' => 'session', 'title' => 'By session', 'rows' => [['label' => 'Asian / Tokyo', 'trades' => 44, 'net' => 23.1, 'win_pct' => 45.5, 'small' => false], ['label' => 'London', 'trades' => 4, 'net' => -1.1, 'win_pct' => 25.0, 'small' => true]]],
                ]],
            'evidence' => [['period' => '2026 Jan–Dec', 'result' => '48 trades, +22.0 R after fees']],
            'backtest' => $bt,
            'paper' => ['stats' => ['trades' => 2, 'wins' => 1, 'win_pct' => 50.0, 'net_r' => 1.1, 'worst_losing_streak' => 1, 'fees_included' => true],
                'since_ms' => 1764800000000, 'shown_until_ms' => 1764999999999, 'trades' => $trades],
            'tag' => $tag('coindcx'),
            'verdict' => ['code' => 'only_in', 'words' => 'Held up only on gold', 'basis' => 'net +22.0 R after fees, ahead of 99.7 % of random runs; lost on silver'],
            'random_beaten_pct' => 99.7, 'random_note' => '1,000 random-entry runs at the same risk',
            'other_markets' => [['market' => 'silver', 'name' => 'Silver', 'status' => 'tested', 'trades' => 40, 'net_r' => -6.2]],
            'equity_curve' => ['unit' => 'R', 'points' => [[1764000000000, 1.0], [1764100000000, 0.0], [1764200000000, 22.04]]],
            'versions' => [['version' => '0.1', 'date' => '2026-12-11', 'change' => '5-minute reading', 'current' => true, 'credit' => 'Meena']],
            'rules_since_ms' => now()->subHours(10)->getTimestampMs(), 'concepts' => ['fvg'],
            'still_fails_if' => [['change' => '3 min', 'trades' => 60, 'net_r' => -4.0, 'random_beaten_pct' => 40.0]],
            'try_it' => ['dials' => [
                ['id' => 'stop', 'label' => 'Stop', 'options' => [['v' => '1', 'label' => 'As written'], ['v' => '2', 'label' => '2× wider']], 'default' => '1'],
                ['id' => 'target', 'label' => 'Target', 'options' => [['v' => '2R', 'label' => '2 R'], ['v' => 'none', 'label' => 'None']], 'default' => '2R']],
                'cells' => ['stop=1|target=2R' => ['trades' => 48, 'net_r' => 22.0, 'win_pct' => 41.7, 'worst_drop_r' => -9.3], 'stop=2|target=2R' => ['trades' => 48, 'net_r' => 11.4, 'win_pct' => 52.1, 'worst_drop_r' => -14.0]],
                'note' => 'Same entries; only the exit changed. Fees per trade in points.'],
            'next_session_ms' => 1765500000000,
            'backtest_trades' => [
                ['entry_ms' => 1760000000000, 'exit_ms' => 1760003600000, 'side' => 'long', 'entry' => '4100', 'stop' => '4092', 'target' => null, 'exit' => '4120', 'result' => 'win', 'r' => 2.4, 'net_pts' => 19.6, 'replay' => 'replay/asiafvg__gold__1760000000000.json', 'what_if_1' => ['before' => 100000, 'after' => 102400, 'change' => 2400]],
                ['entry_ms' => 1760100000000, 'exit_ms' => 1760103600000, 'side' => 'short', 'entry' => '4150', 'stop' => '4158', 'target' => null, 'exit' => '4158', 'result' => 'loss', 'r' => -1.05, 'net_pts' => -8.4, 'replay' => null],
                ['entry_ms' => null, 'exit_ms' => 1760203600000, 'side' => 'short', 'entry' => null, 'stop' => null, 'target' => null, 'exit' => null, 'result' => 'loss', 'r' => -1.0, 'net_pts' => null, 'replay' => null],
            ],
        ], $override);
        $nifty = array_replace($gold, ['v' => 1, 'verdict' => null, 'gallery' => [], 'cover' => null, 'random_beaten_pct' => null, 'random_note' => null, 'other_markets' => [], 'equity_curve' => null,
            'versions' => [], 'still_fails_if' => null, 'next_session_ms' => null, 'backtest_trades' => [], 'what_if' => null,
            'rules' => [['step' => '1', 'text' => 'Mark the first 15 minutes high and low.'], ['step' => '2', 'text' => 'Buy a close above the high.']], 'id' => 'orb', 'name' => 'Opening range break', 'market' => ['key' => 'nifty', 'name' => 'NIFTY 50', 'venue' => 'nse'],
            'source' => null, 'backtest' => array_replace($bt, ['net_r' => -9.5]), 'tag' => $tag('nse'),
            'paper' => ['stats' => ['trades' => 0, 'wins' => 0, 'fees_included' => true], 'since_ms' => null, 'shown_until_ms' => 1762400000000, 'trades' => []]]);
        $card = fn ($d) => ['id' => $d['id'], 'market' => $d['market']['key'], 'name' => $d['name'], 'status' => $d['status'], 'timeframe' => $d['timeframe'],
            'backtest' => $d['backtest'], 'paper' => $d['paper']['stats'], 'tag' => $d['tag'], 'verdict' => $d['verdict'], 'random_beaten_pct' => $d['random_beaten_pct'],
            'cover' => $d['cover'] ? ['thumb' => $d['cover']['thumb']] : null];
        $replay = ['kind' => 'replay', 'v' => 1, 'id' => 'asiafvg', 'market' => 'gold', 'tf' => '5M', 'pause_ms' => 1764900000000,
            'bars' => [[1764899940000, '4215', '4216', '4210', '4211'], [1764900000000, '4211', '4212', '4209', '4210.5']],
            'story' => ['steps' => [['ms' => 1764900000000, 'step' => 'In the trade', 'text' => 'entry 4210.5']], 'levels' => []], 'tag' => $tag('coindcx')];

        File::ensureDirectoryExists($this->labDir.'/strategy');
        File::ensureDirectoryExists($this->labDir.'/replay');
        File::ensureDirectoryExists($this->labDir.'/gallery/asiafvg__gold');
        foreach (['1-light', '1-dark', '2-light', '2-dark', '3-light', '3-dark', '9-light'] as $f) {
            File::put($this->labDir."/gallery/asiafvg__gold/{$f}.webp", 'RIFF0000WEBP');
        }
        File::ensureDirectoryExists($this->labDir.'/cover');
        File::put($this->labDir.'/cover/asiafvg__gold.jpg', "\xFF\xD8\xFFjpeg");
        File::put($this->labDir.'/cover/asiafvg__gold-thumb.webp', 'RIFF0000WEBP');
        File::put($this->labDir.'/cover/asiafvg__gold-crowd.jpg', "\xFF\xD8\xFFcrowd");
        File::ensureDirectoryExists($this->labDir.'/concepts/fvg');
        File::put($this->labDir.'/concepts/index.json', json_encode(['concepts' => [
            ['slug' => 'fvg', 'title' => 'Fair value gap (FVG)', 'summary' => 'Three candles where the middle one moves so fast that the first and third do not overlap.'],
            ['slug' => 'liquidity-sweep', 'title' => 'Liquidity sweep', 'summary' => 'Price runs past an obvious level and comes back.'],
        ], 'strategies' => ['asiafvg' => ['fvg']]]));
        File::put($this->labDir.'/concepts/fvg.json', json_encode([
            'slug' => 'fvg', 'title' => 'Fair value gap (FVG)', 'summary' => 'Three candles where the middle one moves so fast that the first and third do not overlap.',
            'sections' => [['h' => 'What it is', 'text' => 'A gap between the first candle and the third candle.'], ['h' => 'How a rule uses it', 'text' => 'A limit order waits inside the gap.']],
            'body' => ['A gap between the first candle and the third candle.'],
            'pictures' => [['light' => 'concepts/fvg/1-light.webp', 'dark' => 'concepts/fvg/1-dark.webp', 'caption' => 'The gap after the sweep', 'replay' => 'replay/asiafvg__gold__1764900000000.json', 'market' => 'gold', 'id' => 'asiafvg', 'entry_ms' => 1764900000000, 'at_ms' => 1764900060000, 'w' => 800, 'h' => 450]],
            'quiz' => [
                ['q' => 'How many candles make an FVG?', 'options' => ['Two', 'Three', 'Five'], 'answer' => 1, 'why' => 'The first and third candle frame the gap.'],
                ['q' => 'Is an FVG an entry by itself in these rules?', 'options' => ['Yes', 'No'], 'answer' => 1, 'why' => 'The rule waits for price to come back into it.'],
            ],
            'strategies' => [['id' => 'asiafvg', 'market' => 'gold', 'name' => 'Asia sweep FVG 5M']],
        ]));
        File::put($this->labDir.'/concepts/fvg/1-light.webp', 'RIFF0000WEBP');
        File::put($this->labDir.'/concepts/fvg/1-dark.webp', 'RIFF0000WEBP');
        File::put($this->labDir.'/concepts/fvg/secret.webp', 'RIFF0000WEBP');
        File::ensureDirectoryExists($this->labDir.'/weekly');
        File::put($this->labDir.'/weekly/2026-W50.json', json_encode(['week' => '2026-W50', 'from_ms' => 1765000000000, 'to_ms' => 1765600000000,
            'tested' => [['id' => 'asiafvg', 'market' => 'gold', 'name' => 'Asia sweep FVG 5M', 'market_name' => 'Gold', 'badge' => '✅ Held up only in this market']],
            'held_up' => ['asiafvg__gold'], 'words' => '4 tested, 1 held up after fees', 'link_path' => '/lab', 'image' => 'weekly/2026-W50.jpg']));
        File::put($this->labDir.'/weekly/2026-W50.jpg', "\xFF\xD8\xFFjpeg");
        File::ensureDirectoryExists($this->labDir.'/faceoff');
        $side = fn (string $id, string $name, ?float $r = null, int $n = 0) => ['key' => $id.'__gold', 'id' => $id, 'market' => 'gold', 'name' => $name] + ($r === null ? [] : ['net_r' => $r, 'trades' => $n, 'win_pct' => 50]);
        $soon = now()->addDay()->getTimestampMs();
        File::put($this->labDir.'/faceoff/2099-01-01.json', json_encode(['id' => '2099-01-01', 'title' => 'January 2099', 'from_ms' => $soon, 'to_ms' => $soon + 86400000 * 30,
            'picks_close_ms' => $soon, 'final' => false, 'pairs' => [['id' => 'gold-1', 'market' => 'gold', 'market_name' => 'Gold',
                'a' => $side('asiafvg', 'Asia sweep FVG 5M'), 'b' => $side('asiabox', 'Asia box breakout'), 'result' => ['winner' => null]]]]));
        File::put($this->labDir.'/faceoff/2026-11-01.json', json_encode(['id' => '2026-11-01', 'title' => 'November 2026', 'from_ms' => 1761935400000, 'to_ms' => 1764527399000,
            'picks_close_ms' => 1761935400000, 'final' => true, 'pairs' => [['id' => 'gold-1', 'market' => 'gold', 'market_name' => 'Gold',
                'a' => $side('asiafvg', 'Asia sweep FVG 5M', 3.2, 6), 'b' => $side('asiabox', 'Asia box breakout', -1.5, 5),
                'result' => ['a_r' => 3.2, 'a_n' => 6, 'b_r' => -1.5, 'b_n' => 5, 'winner' => 'a']]]]));
        File::put($this->labDir.'/faceoff/bad-name.json', '{}');
        File::ensureDirectoryExists($this->labDir.'/sessions');
        $day = now('Asia/Kolkata')->subDays(2)->toDateString();
        $start = now()->subDays(2)->startOfDay()->getTimestampMs();
        $sess = fn (string $date, string $market, int $lag) => ['id' => 'asiafvg', 'market' => $market, 'market_name' => 'Gold', 'name' => 'Asia sweep FVG 5M', 'date' => $date,
            'tz' => 'America/New_York', 'session_name' => 'Asia session', 'from_ms' => $start - 3600000, 'start_ms' => $start, 'end_ms' => $start + 28800000,
            'bars' => [[$start, 4200, 4205, 4198, 4203], [$start + 60000, 4203, 4206, 4201, 4204]],
            'lines' => [['kind' => 'box', 'label' => 'Box high', 'price' => 4206, 'from_ms' => $start, 'to_ms' => $start + 7200000]],
            'trades' => [], 'words' => 'No setup: price did not sweep the box.', 'tag' => ['label' => 'Paper trade · shown 1 day late · education only', 'lag_days' => $lag]];
        File::put($this->labDir."/sessions/asiafvg__gold__{$day}.json", json_encode($sess($day, 'gold', 1)));
        $today = now('Asia/Kolkata')->toDateString();
        File::put($this->labDir."/sessions/asiafvg__gold__{$today}.json", json_encode($sess($today, 'gold', 1)));
        File::put($this->labDir."/sessions/orb__nifty__{$day}.json", json_encode(['id' => 'orb'] + $sess($day, 'nifty', 30)));
        File::put($this->labDir.'/index.json', json_encode(['kind' => 'index', 'v' => 2, 'published_ms' => 1765000000000, 'strategies' => [$card($gold), $card($nifty)]]));
        File::put($this->labDir.'/strategy/asiafvg__gold.json', json_encode($gold));
        File::put($this->labDir.'/strategy/orb__nifty.json', json_encode($nifty));
        File::put($this->labDir.'/replay/asiafvg__gold__1764900000000.json', json_encode($replay));
        File::put($this->labDir.'/replay/asiafvg__gold__1764990000000.json', json_encode($replay));
        File::put($this->labDir.'/replay/asiafvg__gold__1760000000000.json', json_encode(['v' => 3, 'tf_ms' => 300000] + $replay));
        File::put($this->labDir.'/replay/asiafvg__gold__1760100000000.json', json_encode($replay));

        config(['public_lab.snapshot_path' => $this->labDir]);
        $this->app->forgetInstance(LabSnapshotRepository::class);
    }

    protected function tearDownLab(): void
    {
        if (isset($this->labDir)) {
            File::deleteDirectory($this->labDir);
        }
    }
}
