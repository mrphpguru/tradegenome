<?php

namespace App\Domain\StrategyCompiler\Blocks;

/**
 * The plain-words rule sheet of a valid IR, from the blocks' own "words" templates (one source for the approval page,
 * the stored version's rule text and the Gemini prompt).
 */
final class IrRenderer
{
    private const DAYS = ['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun'];

    /** @var array<string, array{label: string, n: int}> */
    private array $steps = [];

    private string $zone = '';

    private string $tzName = 'UTC';

    public function __construct(private readonly Vocabulary $vocabulary)
    {
    }

    /**
     * @return list<array{part: string, label: string, text: string}>
     */
    public function lines(array $ir): array
    {
        $this->zone = str_replace('_', ' ', substr((string) strrchr('/'.$ir['tz'], '/'), 1));
        $this->tzName = (string) $ir['tz'];
        $this->steps = [];
        foreach ($ir['setup'] as $i => $step) {
            $def = $this->vocabulary->block($step['block']);
            $this->steps[$step['id']] = ['label' => $def['label'], 'n' => $i + 1, 'block' => $step['block']];
        }
        $out = [[
            'part' => 'market',
            'label' => 'Market',
            'text' => sprintf('%s on %s candles, %s, times in %s, at most %d %s a day, %s',
                strtoupper($ir['market']), $this->tf($ir['tf']), $this->days($ir['days']), $this->zone,
                $max = $ir['max_trades_per_day'] ?? 1, $max === 1 ? 'trade' : 'trades',
                match ($ir['side'] ?? 'both') {
                    'long' => 'buys only',
                    'short' => 'sells only',
                    default => ($ir['direction_from'] ?? null) === null && OptionCatalog::fixedLegs($ir['position'] ?? null)
                        ? 'no direction needed: each leg keeps its own type'
                        : 'direction from '.$this->stepName((string) ($ir['direction_from'] ?? '')),
                }),
        ]];
        if (($day = $this->dayLimits($ir['day_limits'] ?? [])) !== '') {
            $out[] = ['part' => 'day', 'label' => 'Day limits', 'text' => $day];
        }
        foreach ($ir['setup'] as $i => $step) {
            $out[] = ['part' => 'setup', 'label' => 'Step '.($i + 1), 'text' => $this->block($step, $step)];
        }
        foreach ($this->wayWords($ir) as $w) {
            $out[] = ['part' => 'way', 'label' => $w['label'], 'text' => $w['text']];
        }
        foreach (['entry', 'stop', 'target'] as $part) {
            $text = $part === 'entry' && ($ir['entry']['params']['type'] ?? null) === 'close'
                ? "At the signal candle's close"
                : $this->unlabelled(ucfirst($part), $this->block($ir[$part]));
            $out[] = ['part' => $part, 'label' => ucfirst($part), 'text' => $text];
        }
        foreach (['manage', 'exit'] as $part) {
            foreach ($ir[$part] ?? [] as $b) {
                $out[] = ['part' => $part, 'label' => ucfirst($part), 'text' => $this->unlabelled(ucfirst($part), $this->block($b))];
            }
        }
        if (($trade = OptionCatalog::words($ir['position'] ?? null)) !== '') {
            array_splice($out, 1 + (int) (($out[1]['part'] ?? '') === 'day') + count($ir['setup']) + count($this->wayWords($ir)), 0,
                [['part' => 'position', 'label' => 'What you trade', 'text' => $trade]]);
            foreach (OptionCatalog::exitWords($ir['position']) as $w) {
                $out[] = ['part' => 'exit', 'label' => 'Exit', 'text' => $w];
            }
        }

        return $out;
    }

    /**
     * The public rule sheet (publiclab rule-sheet parts) for an approved rule: full sentences from the blocks, the
     * video times as "at". Costs carry {fee_pct} and {slip_pct}, filled per market by Sentinel's bench (its owner).
     *
     * @param  array<string, string>  $marks  IR part path => video time
     * @return array{idea: string, rules: list<array{part: string, title: string, text: string, at: ?string}>}
     */
    public function sheet(array $ir, ?string $idea = null, array $marks = []): array
    {
        $lines = $this->lines($ir);
        $reading = isset($ir['source']['url']) ? ' This is our reading of the video\'s rules; the creator can confirm or correct it.' : '';
        $rules = [['part' => 'idea', 'title' => 'The idea', 'text' => $this->sentence(trim($idea ?: $ir['name'])).$reading, 'at' => null]];
        $n = ['setup' => 0, 'manage' => 0, 'exit' => 0];
        $manage = $exits = [];
        foreach ($lines as $l) {
            $key = isset($n[$l['part']]) ? $l['part'].'['.($n[$l['part']]++).']' : $l['part'];
            $at = $marks[$key] ?? null;
            match ($l['part']) {
                'market' => $rules[] = ['part' => 'market_time', 'title' => 'Market and time', 'text' => $this->sentence($l['text']), 'at' => $at],
                'day' => $rules[] = ['part' => 'day_limits', 'title' => 'Day limits', 'text' => $this->sentence($l['text']), 'at' => $at],
                'setup' => $rules[] = ['part' => 'setup', 'title' => 'Setup '.$n['setup'].': '.$this->vocabulary->block($ir['setup'][$n['setup'] - 1]['block'])['label'],
                    'text' => $this->sentence($l['text']), 'at' => $at],
                'position' => $rules[] = ['part' => 'position', 'title' => 'What you trade', 'text' => $this->sentence($l['text']), 'at' => $at],
                'way' => $rules[] = ['part' => 'way', 'title' => $l['label'], 'text' => $this->sentence($l['text']).' Checked when the setup completes. Neither side true: the rule waits for the next setup that day.', 'at' => $at],
                'entry' => $rules[] = ['part' => 'entry', 'title' => 'Entry', 'text' => $this->sentence($l['text']).' Not filled in time: no trade, and the rule waits for the next start that day. A start that comes while the order is still waiting is passed over. The fill is the level itself, or the 1-minute open when it opened beyond it.', 'at' => $at],
                'stop' => $rules[] = ['part' => 'stop', 'title' => 'Stop loss', 'text' => $this->sentence($l['text']), 'at' => $at],
                'target' => $rules[] = ['part' => 'target', 'title' => 'Target', 'text' => $this->sentence($l['text']), 'at' => $at],
                'manage' => $manage[] = $this->sentence($l['text']),
                'exit' => $exits[] = $this->sentence($l['text']),
            };
        }
        $rules[] = ['part' => 'management', 'title' => 'While the trade is open',
            'text' => $manage ? implode(' ', $manage) : 'Nothing is changed: no trailing stop, no break-even move, no partial exit.', 'at' => null];
        $rules[] = ['part' => 'exit', 'title' => 'How a trade ends',
            'text' => trim('The stop or the target, whichever is touched first (both in the same 1-minute candle count as the stop). '.implode(' ', $exits)), 'at' => null];
        $max = $ir['max_trades_per_day'] ?? 1;
        $rules[] = ['part' => 'risk', 'title' => 'Risk',
            'text' => '1 R = the distance from the entry to the stop, so a stop-out loses about 1 R plus costs. At most '.$max.' '.($max === 1 ? 'trade' : 'trades').' a day. Results are counted in R after costs.', 'at' => null];
        $rules[] = ['part' => 'costs', 'title' => 'Costs counted',
            'text' => 'A fee of {fee_pct} % on the entry and on the exit, plus slippage of {slip_pct} % of the entry price, on every trade.', 'at' => null];

        return ['idea' => $rules[0]['text'], 'rules' => $rules];
    }

    /**
     * "When should the trade start?" as one short story (Step 3 plan, owner 21 Dec 2026: every trade is a story):
     * the start, the only-if checks and the guard rails, each a plain sentence.
     *
     * @return array{start: string, ways: list<string>, neither: string, guard: string}
     */
    public function trigger(array $ir, bool $plain = false): array
    {
        $this->lines($ir);  // sets the zone and the step names
        $steps = array_map(fn ($st) => (($plain || in_array($st['block'], ['trend_line', 'structure', 'level', 'candle_shape', 'zone'], true))
            && $this->sessionStart($st) === null && ($said = $this->plainStart($st)) !== null ? $said.$this->when('', $st)
            : ($plain || in_array($st['block'], ['trend_line', 'structure', 'level', 'candle_shape', 'zone'], true) ? $this->plainStart($st) : $this->sessionStart($st)))
            ?? $this->lower($this->unlabelled($this->vocabulary->block($st['block'])['label'], $this->block($st, $st))), $ir['setup']);
        $one = $ir['setup'][0] ?? null;
        $atClock = count($ir['setup']) === 1 && $one['block'] === 'at_time' && isset($one['window']['from']) && (int) ($one['params']['after_min'] ?? 0) === 0;
        $max = $ir['max_trades_per_day'] ?? 1;
        $guard = [$this->days($ir['days'] ?? []), 'at most '.$max.' '.($max === 1 ? 'trade' : 'trades').' a day'];
        if (($day = $this->dayLimits($ir['day_limits'] ?? [])) !== '') {
            $guard[] = $this->lower($day);
        }

        return [
            'start' => $steps === [] ? '' : $this->sentence($atClock && $one['window']['from'] === '' ? 'Start at a time you still have to pick' : ($atClock
                ? 'Start at '.$one['window']['from'].' '.($this->zone === 'Kolkata' ? 'IST' : $this->zone).\App\Domain\MarketData\Sessions\SessionCatalog::inIst($one['window']['from'], null, $this->tzName)
                : 'Start when '.implode(', then ', $steps))),
            'ways' => array_map(fn ($w) => $this->sentence(($plain && $w['side'] === 'any' ? 'Only if '.\Illuminate\Support\Str::after($w['text'], 'Trade if ') : $w['text'])
                .($w['side'] === 'any' ? $this->alike($ir) : '')), $this->wayWords($ir, true, $plain)),
            'neither' => match (true) {
                ($ir['ways'] ?? []) === [] => '',
                $plain && collect($ir['ways'])->every(fn ($w) => ($w['side'] ?? null) === 'any') => 'Not all true? No trade at that start.',
                default => 'Neither? No trade at that start.',
            },
            'guard' => ucfirst($this->sentence(($guard[0] === 'every day' ? '' : 'On ').implode(', ', $guard))),
        ];
    }

    /**
     * What a start's own words leave open, for the Start card (owner's test 25 Dec 2026): the two RSI levels of "either way", and
     * when a candle that closes with the market starts the trade (ir_eval._closes).
     *
     * @return list<string>
     */
    public function startNotes(array $ir): array
    {
        $st = $ir['setup'][0] ?? [];
        $p = $st['params'] ?? [];
        $out = [];
        if (($st['block'] ?? null) === 'rsi' && ($p['condition'] ?? '') === 'cross_with_direction' && is_numeric($p['level'] ?? null)) {
            $out[] = 'Buy when the RSI crosses up through '.self::num((float) $p['level']).', sell when it crosses down through '.self::num(100 - (float) $p['level']).'.';
        }
        $tf = $p['tf'] ?? '';
        $sessions = \App\Domain\MarketData\Sessions\SessionCatalog::class;
        $india = $sessions::clockHours($ir['market'] ?? null);
        if ($india !== null && in_array($tf, ['4h', '1d'], true)) {
            $out[] = ($tf === '1d' ? 'A daily candle closes when the market does' : "The day's last 4-hour candle closes when the market does")
                .", so its trade starts at the next open, {$india['open']} IST.";
        } elseif ($tf === '1d' && isset($st['window']['from'])) {
            $zone = str_replace('_', ' ', substr((string) strrchr('/'.($ir['tz'] ?? 'UTC'), '/'), 1));
            $out[] = 'A daily candle ends at 17:00 New York'.$sessions::inIst('17:00', null, 'America/New_York').', so its trade starts at '
                .$st['window']['from'].' '.$zone.$sessions::inIst($st['window']['from'], null, (string) ($ir['tz'] ?? 'UTC')).'.';
        }
        $items = array_map('strval', ($st['block'] ?? null) === 'level' || (($st['block'] ?? null) === 'candle_shape' && ($p['where'] ?? '') === 'level') ? (array) ($p['items'] ?? []) : []);
        if ($tf === '1d' && $items !== []) {  // one daily candle a day: what it can never do at a level that lives one day
            $today = array_filter($items, fn ($x) => str_starts_with($x, 'session:') || $x === 'open:day');
            $once = in_array($p['what'] ?? '', ['retest', 'bounce'], true) && $st['block'] === 'level'
                ? array_filter($items, fn ($x) => str_starts_with($x, 'lvl:prev') && $x !== 'lvl:prev_week') : [];
            $never = count($today) + count($once) === count($items) ? 'This start can never happen: ' : '';
            if ($today !== []) {
                $out[] = ($never ?: 'Note: ')."today's levels are only known after the daily candle has begun, so a daily candle never starts a trade from them. Pick a smaller candle.";
            }
            if ($once !== []) {
                $out[] = ($never ?: 'Note: ')."an earlier day's or session's high and low last for one daily candle, too short to come back to them. Pick a smaller candle, or last week's levels.";
            }
        }
        $mark = ['trend_line' => 'trendline', 'structure' => 'market_structure', 'zone' => $p['zone'] ?? 'sr_zone'][$st['block'] ?? ''] ?? null;
        if ($tf === '1d' && $mark !== null) {  // the engine's warm-up (marks/indicators.warm), longer than most markets' stored days
            $set = MarkCatalog::entry($mark)['settings'];
            $days = ($set['warmup_periods'] ?? 2) * ($set['max_age'] ?? ($set['warm_swings'] * (int) ($p['swing'] ?? $set['swing'])));
            $out[] = "On daily candles this start first reads {$days} past trading days. Where fewer are stored it makes no trade; a 4-hour or smaller candle needs far less.";
        }
        if (in_array($tf, ['4h', '1d'], true) && ! collect($ir['exit'] ?? [])->contains(fn ($b) => in_array($b['block'] ?? null, ['time_exit', 'time_in_trade'], true))) {
            $out[] = 'A trade that has reached neither its stop nor its target after 3 days is closed then.';
        }

        return $out;
    }

    /** An exit time at or before the clock the trade starts at: the engine closes it the next day (ir_eval.Day.next_at). */
    private function overnight(array $ir, array $exit): bool
    {
        $s = count($ir['setup'] ?? []) === 1 ? $ir['setup'][0] : [];
        $from = $s['window']['from'] ?? '';
        if (isset($s['window']['session'])) {
            $clock = \App\Domain\MarketData\Sessions\SessionCatalog::clock($s['window'], (string) ($ir['tz'] ?? 'UTC'));
            $from = $clock === null ? '' : date('H:i', strtotime('2000-01-01 '.$clock['from'].' UTC') + 60 * (int) ($s['params']['after_min'] ?? 0));
        }

        return ($s['block'] ?? null) === 'at_time' && $from !== '' && ($exit['params']['at'] ?? '') !== '' && $exit['params']['at'] <= $from;
    }

    /**
     * Owner 24 Dec 2026 ("Yes" to the story saying it): a check of one fixed side (above / below) in a box that gates
     * both buys and sells holds for both, which a trader may not expect ("sells also need price above the EMA 200").
     */
    private function alike(array $ir): string
    {
        if (in_array($ir['side'] ?? 'both', ['long', 'short'], true)) {
            return '';
        }
        $sides = [];
        foreach ($ir['ways'] ?? [] as $w) {
            foreach (($w['side'] ?? 'any') === 'any' ? $w['all'] ?? [] : [] as $b) {
                $one = $this->vocabulary->block((string) ($b['block'] ?? ''))['one_side'] ?? null;
                $v = $one ? ($b['params'][$one['side']] ?? null) : null;
                if (in_array($v, ['above', 'below'], true)) {
                    $sides[$v] = true;
                }
            }
        }
        if ($sides === []) {
            return '';
        }
        $hint = count($sides) === 2 ? 'To flip a check for sells, pick “on the trade\'s side”.'
            : (isset($sides['above']) ? 'To need below for sells, pick “on the trade\'s side”.' : 'To need above for buys, pick “on the trade\'s side”.');

        return ', for buys and for sells alike. ('.$hint.')';
    }

    /**
     * A start by session name (owner 25 Dec 2026), in the session's own clock with IST: "it is 10:00 Tokyo (06:30 IST) and the first
     * hour (IB) of the Tokyo session is over". Null for any other start.
     */
    private function sessionStart(array $st): ?string
    {
        $catalog = \App\Domain\MarketData\Sessions\SessionCatalog::class;
        $is = $catalog::sessionStart($st);
        if ($is === null) {
            return null;
        }
        $s = $is['session'];
        $the = $catalog::spoken($s['name']);
        $at = fn (string $t, string $tz, ?string $to = null) => $t.($to === null ? '' : '–'.$to).' '.$catalog::city($tz).($tz === 'Asia/Kolkata' ? '' : ' ('.$catalog::istAllYear($t, $tz, $to).')');
        $hour = $s['ib'] === null ? 'first hour' : 'first hour (IB)';
        $candle = 'a '.($this->vocabulary->all()['timeframe_words'][$st['params']['tf'] ?? '15m'] ?? '15-minute').' candle closes above ';

        return match ($is['when']) {
            'open' => $the.($s['ib'] === null ? ' starts' : ' opens').', at '.$at($s['open'], $s['tz']),
            'after' => "the {$hour} of {$the} is over, at ".$at($s['ib_end'], $s['tz']),
            'over' => $the.' is over, at '.$at($s['close'], $s['close_tz']),
            'range' => "{$the} is over, at {$at($s['close'], $s['close_tz'])}, and {$candle}its high, to buy; or closes below its low, to sell, until the trading day ends",
            default => "{$candle}the high of the {$hour} of {$the}, to buy; or closes below its low, to sell, "
                .($s['tz'] === 'Asia/Kolkata' ? "from {$s['ib_end']} IST until the market closes" : 'between '.$at($s['ib_end'], $s['tz'], $s['close'])),
        };
    }

    /** @return array<string, string> setup step id => "Start the trade when …", told in that step of a trade's Story */
    public function startWords(array $ir): array
    {
        $out = [];
        foreach ($ir['setup'] ?? [] as $st) {
            if (isset($st['id']) && ($plain = $this->plainStart($st)) !== null) {
                $out[(string) $st['id']] = 'Start the trade when '.$plain;
            }
        }

        return $out;
    }

    /**
     * An EMA start in builder English (owner 23 Dec 2026, crypto: "a 15-minute candle closes above the 20-period average
     * line (EMA 20)"), from the vocabulary's timeframe_words and the condition's plain sentence; null for other starts.
     */
    public function plainStart(array $st): ?string
    {
        $all = $this->vocabulary->all();
        if (($on = $this->sessionStart($st)) !== null) {
            return $on;
        }
        if (($st['block'] ?? null) === 'ema_cross') {
            $p = $st['params'] ?? [];
            $c = $p['condition'] ?? 'cross_with_direction';
            $plain = $all['blocks']['ema_cross']['params']['condition']['plain'][$c]['sentence'] ?? $c;

            return 'the EMA '.(int) ($p['fast'] ?? 9).' '.$plain.' the EMA '.(int) ($p['slow'] ?? 21).' on '
                .($all['timeframe_words'][$p['tf'] ?? '15m'] ?? ($p['tf'] ?? '15m')).' candles'.($c === 'cross_with_direction' ? ': up to buy, down to sell' : '');
        }
        if (($st['block'] ?? null) === 'trend_line') {  // price action (owner 24 Dec 2026)
            $p = ($st['params'] ?? []) + array_map(fn ($s) => $s['default'], $all['blocks']['trend_line']['params']);
            $said = str_replace('{tf}', $all['timeframe_words'][$p['tf']] ?? $p['tf'], $all['blocks']['trend_line']['params']['what']['plain'][$p['what']]['sentence']);
            $line = array_filter([$p['slope'] === 'both' ? '' : ($p['slope'] === 'flat' ? 'flat lines only' : 'sloping lines only'),
                'joining '.($p['join'] === 'body' ? 'candle bodies' : 'wicks'), 'with '.(int) $p['touches'].' or more touches',
                $p['confirm'] === 'second' && $p['what'] !== 'bounce' ? 'and two closes in a row across it' : '']);

            return $said.' ('.implode(', ', $line).')';
        }
        if (($st['block'] ?? null) === 'structure') {  // price action (owner 24 Dec 2026)
            $p = ($st['params'] ?? []) + array_map(fn ($s) => $s['default'], $all['blocks']['structure']['params']);

            return str_replace('{tf}', $all['timeframe_words'][$p['tf']] ?? $p['tf'], $all['blocks']['structure']['params']['what']['plain'][$p['what']]['sentence'])
                .((int) $p['swing'] === $all['blocks']['structure']['params']['swing']['default'] ? '' : ' (swings of '.(int) $p['swing'].' candles)');
        }
        if (($st['block'] ?? null) === 'level') {  // price action (owner 24 Dec 2026)
            $p = ($st['params'] ?? []) + array_map(fn ($s) => $s['default'] ?? null, $all['blocks']['level']['params']);
            $said = str_replace('{tf}', $all['timeframe_words'][$p['tf']] ?? $p['tf'], $all['blocks']['level']['params']['what']['plain'][$p['what']]['sentence'] ?? $p['what']);

            return $said.($p['confirm'] === 'second' && $p['what'] !== 'bounce' ? ' (two closes in a row past it make a break)' : '').$this->levelList($p['items'] ?? []);
        }
        if (($st['block'] ?? null) === 'zone') {  // price action (owner 24 Dec 2026)
            $def = $all['blocks']['zone']['params'];
            $p = ($st['params'] ?? []) + array_map(fn ($s) => $s['default'] ?? null, $def);
            $z = $def['zone']['plain'][$p['zone']];
            $own = fn (string $k) => (float) $p[$k] !== (float) $def[$k]['default'];  // only what differs from the library's own settings
            $more = array_filter([$p['zone'] === 'sr_zone' && $own('touches') ? (int) $p['touches'].' or more touches' : '',
                $p['zone'] === 'sr_zone' && $own('height_atr') ? 'touches at most '.(float) $p['height_atr'].' ATR apart' : '',
                $p['zone'] === 'supply_demand' && $own('move_atr') ? 'the strong move closes at least '.(float) $p['move_atr'].' ATR away' : '',
                $p['zone'] !== 'supply_demand' && $own('swing') ? 'swings of '.(int) $p['swing'].' candles' : '',
                ! empty($p['formed_in']) ? 'only zones made in '.MarkCatalog::words((string) $p['formed_in'][0], $this->tzName) : '']);  // zone-window-1, 28 Dec 2026

            $said = strtr($z['sentences'][$p['what']] ?? $def['what']['plain'][$p['what']]['sentence'], ['{under}' => $z['under'], '{over}' => $z['over']]);

            return strtr($said, ['{tf}' => $all['timeframe_words'][$p['tf']] ?? $p['tf'], '{part}' => $def['part']['words'][$p['part']] ?? $p['part']])
                .($more === [] ? '' : ' ('.implode(', ', $more).')');
        }
        if (($st['block'] ?? null) === 'candle_shape') {  // price action (owner 24 Dec 2026)
            $def = $all['blocks']['candle_shape']['params'];
            $p = ($st['params'] ?? []) + array_map(fn ($s) => $s['default'] ?? null, $def);
            $more = array_filter([(float) $p['min_atr'] > 0 ? 'at least '.(float) $p['min_atr'].' ATR tall' : '',
                $p['where'] === 'swing' && (int) $p['swing'] !== $def['swing']['default'] ? 'swings of '.(int) $p['swing'].' candles' : '']);

            return strtr($def['what']['plain'][$p['what']]['sentence'], ['{tf}' => $all['timeframe_words'][$p['tf']] ?? $p['tf'], '{at}' => $def['where']['plain'][$p['where']]])
                .($more === [] ? '' : ' ('.implode(', ', $more).')').($p['where'] === 'level' ? $this->levelList($p['items'] ?? []) : '');
        }
        if (in_array($st['block'] ?? null, ['macd_cross', 'supertrend_flip', 'bands_break'], true)) {  // library starts (24 Dec 2026)
            $b = $all['blocks'][$st['block']];
            $p = $st['params'] ?? [];
            $c = $p['condition'] ?? 'cross_with_direction';
            $said = $b['params']['condition']['plain'][$c]['sentence'] ?? $c;
            $tfw = $all['timeframe_words'][$p['tf'] ?? $b['params']['tf']['default']] ?? ($p['tf'] ?? '');
            $num = fn (string $k) => rtrim(rtrim(number_format((float) ($p[$k] ?? $b['params'][$k]['default']), 2, '.', ''), '0'), '.');
            $way = $c === 'cross_with_direction' ? (! empty($p['fade']) ? ': up to sell, down to buy (against the move)' : ': up to buy, down to sell')
                : (! empty($p['fade']) ? ', trading against the move' : '');

            return match ($st['block']) {
                'macd_cross' => 'on '.$tfw.' candles the MACD line ('.$num('fast').', '.$num('slow').', '.$num('signal').') '.$said.' its signal line',
                'supertrend_flip' => 'on '.$tfw.' candles Supertrend ('.$num('period').', '.$num('mult').') '.$said,
                default => 'a '.$tfw.' candle '.$said.' the Bollinger bands ('.$num('period').', '.$num('std').')',
            }.$way;
        }
        if (($st['block'] ?? null) !== 'ema') {
            return null;
        }
        $cond = $all['blocks']['ema']['params']['condition'];
        $p = $st['params'] ?? [];
        $c = $p['condition'] ?? 'cross_with_direction';
        $n = (int) ($p['period'] ?? 20);
        $tf = $p['tf'] ?? '15m';

        return 'a '.($all['timeframe_words'][$tf] ?? $tf).' candle '.($cond['plain'][$c]['sentence'] ?? $cond['words'][$c] ?? $c)
            .' the '.$n.'-period average line (EMA '.$n.')'.($c === 'cross_with_direction' ? ': up to buy, down to sell' : '');
    }

    /**
     * "When to exit?" as the end of the trade's story (Step 4, owner 21 Dec 2026): what closes the whole trade (first one
     * wins), what happens while it is open, and near expiry. Plain sentences; ₹ in Indian grouping.
     *
     * @return array{close: string, open: list<string>, expiry: string}
     */
    public function ending(array $ir): array
    {
        $this->lines($ir);
        $pos = $ir['position'] ?? null;
        $options = ! OptionCatalog::tradesChart($pos);
        $fixed = OptionCatalog::fixedLegs($pos);
        $name = strtoupper((string) ($ir['market'] ?? ''));
        $amount = fn (array $x, string $what) => str_ends_with($x['kind'], '_inr') ? '₹'.self::inr($x['value']).($what === '' ? '' : ' '.$what)
            : self::num($x['value']).'% of the premium';
        $close = $open = [];
        $exits = [];
        foreach ((array) ($pos['exits'] ?? []) as $x) {
            $exits[$x['kind']] = $x;
        }
        foreach (['profit_inr', 'profit_pct_of_premium'] as $k) {
            if (isset($exits[$k])) {
                $close[] = 'profit reaches '.$amount($exits[$k], '');
            }
        }
        foreach (['loss_inr', 'loss_pct_of_premium'] as $k) {
            if (isset($exits[$k])) {
                $close[] = 'loss reaches '.$amount($exits[$k], '');
            }
        }
        $st = $ir['stop']['params'] ?? [];
        $tg = $ir['target']['params'] ?? [];
        if ($options) {
            if (($st['at'] ?? null) === 'points' && $fixed && ($tg['kind'] ?? null) === 'points') {
                $close[] = $name.' moves '.self::num($st['points']).' points either way';
            } else {
                if (($tg['kind'] ?? null) === 'points') {
                    $close[] = $name.' moves '.self::num($tg['points']).' points your way';
                }
                if (($st['at'] ?? null) === 'points') {
                    $close[] = $name.' moves '.self::num($st['points']).' points against you';
                } elseif (($st['at'] ?? 'none') !== 'none') {
                    $close[] = 'the chart stop is hit ('.$this->lower($this->unlabelled('Stop', $this->block($ir['stop']))).')';
                }
            }
        } else {
            $close[] = 'the stop is hit ('.$this->lower($this->unlabelled('Stop', $this->block($ir['stop']))).')';
            if (($tg['kind'] ?? 'none') !== 'none') {
                $close[] = 'the target is reached ('.$this->lower($this->unlabelled('Target', $this->block($ir['target']))).')';
            }
        }
        foreach ($ir['exit'] ?? [] as $b) {
            $close[] = match ($b['block']) {
                'time_exit' => 'at '.($this->zone === 'Kolkata' ? ($b['params']['at'] ?? '').' IST'
                    : $this->value($this->vocabulary->block('time_exit'), 'at', $b['params'] ?? [], null)).($this->overnight($ir, $b) ? ', the next trading day' : ''),
                'time_in_trade' => 'it has been open for '.OpenFor::words((int) ($b['params']['minutes'] ?? 0)),
                'signal_flip' => 'the signal flips',
                default => $this->lower($this->unlabelled('Exit', $this->block($b))),
            };
        }
        $whole = $options ? 'Close the whole trade when ' : 'Close the trade when ';
        $closeText = match (count($close)) {
            0 => '',
            1 => $whole.$close[0].'.',
            default => $whole.implode(', ', array_slice($close, 0, -1)).', or '.end($close).', whichever comes first.',
        };
        foreach (['lock_inr', 'lock_pct_of_premium'] as $k) {
            if (isset($exits[$k])) {
                $x = $exits[$k];
                $pct = $k === 'lock_pct_of_premium';
                $open[] = 'Once profit passes '.($pct ? self::num($x['value']).'% of the premium' : '₹'.self::inr($x['value']))
                    .', never let it fall below '.($pct ? self::num($x['keep'] ?? 0).'%' : '₹'.self::inr($x['keep'] ?? 0)).'.';
            }
        }
        $ls = (array) ($pos['leg_stop'] ?? []);
        if (($ls['pct'] ?? 0) > 0) {
            $open[] = 'Stop each leg if its price moves '.self::num($ls['pct']).'% against it'
                .(($ls['others_to_cost'] ?? false) ? '; then move the other legs to cost.' : '.');
        }
        foreach (['all' => 'Each leg', 'sold' => 'Sold legs', 'bought' => 'Bought legs'] as $k => $who) {
            if (! empty($pos['leg_rules'][$k])) {
                $open[] = $who.': '.OptionCatalog::legRuleWords($pos['leg_rules'][$k]).'.';
            }
        }
        foreach (array_values((array) ($pos['legs'] ?? [])) as $j => $lg) {
            if (! empty($lg['exit'])) {
                $open[] = 'Leg '.($j + 1).' ('.OptionCatalog::legName($lg).'): '.OptionCatalog::legRuleWords($lg['exit']).'.';
            }
        }
        foreach (['half_inr', 'half_pct_of_premium'] as $k) {
            if (isset($exits[$k])) {
                $open[] = 'Take half off at '.($k === 'half_inr' ? '₹'.self::inr($exits[$k]['value']).' profit' : self::num($exits[$k]['value']).'% of the premium').'.';
            }
        }
        foreach ($ir['manage'] ?? [] as $b) {
            $open[] = $this->sentence(ucfirst($this->unlabelled('Manage', $this->block($b))));
        }
        $expiry = '';
        if ($options) {
            $expiry = isset($exits['before_expiry_days'])
                ? 'Close '.self::num($exits['before_expiry_days']['value']).' '.((int) $exits['before_expiry_days']['value'] === 1 ? 'day' : 'days').' before expiry.'
                : (OptionCatalog::held($ir) ? 'Otherwise hold to expiry.' : '');
        }
        if (OpenFor::capped($ir)) {
            $expiry = trim($expiry.' It closes after '.OpenFor::CAP_DAYS.' days at the latest.');
        }
        if (OpenFor::long($ir)) {
            $expiry = trim($expiry.' One trade at a time: the next can start once this one has closed.');
        }

        return ['close' => $closeText, 'open' => $open, 'expiry' => $expiry];
    }

    /** ₹ amounts in Indian grouping: 150000 → 1,50,000. */
    public static function inr(mixed $v): string
    {
        $f = (float) $v;
        $int = (string) (int) floor(abs($f));
        $dec = $f == floor($f) ? '' : '.'.str_pad((string) round((abs($f) - floor(abs($f))) * 100), 2, '0', STR_PAD_LEFT);
        $head = strlen($int) > 3 ? substr($int, 0, -3) : '';
        $grouped = ($head !== '' ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $head).',' : '').substr($int, -3);

        return ($f < 0 ? '−' : '').$grouped.$dec;
    }

    private static function num(mixed $v): string
    {
        $f = (float) $v;

        return $f == (int) $f ? (string) (int) $f : rtrim(rtrim(sprintf('%.4F', $f), '0'), '.');
    }

    /** One block's words in the rule's zone (the builder's examples and sentences). */
    public function words(array $b, array $ir, bool $plain = false): string
    {
        $this->zone = str_replace('_', ' ', substr((string) strrchr('/'.($ir['tz'] ?? 'UTC'), '/'), 1));
        $this->tzName = (string) ($ir['tz'] ?? 'UTC');

        return $this->block($b, null, $plain);
    }

    /** One start step in words, with its own time window. */
    public function step(array $ir, int $i): string
    {
        $this->lines($ir);

        return $this->block($ir['setup'][$i], $ir['setup'][$i]);
    }

    /**
     * The Which-way boxes in words, one per side: "Buy if A and B, or if C" (short: for the story).
     *
     * @return list<array{label: string, text: string, side: string}>
     */
    public function wayWords(array $ir, bool $story = false, bool $plain = false): array
    {
        $by = [];
        foreach ($ir['ways'] ?? [] as $w) {
            $lines = array_map(fn ($b) => $this->block($b, null, $plain), $w['all'] ?? []);
            if ($lines !== []) {
                $by[$w['side']][] = implode(' and ', $lines);
            }
        }
        $out = [];
        foreach (['long' => 'Buy if', 'short' => 'Sell if', 'any' => 'Trade if'] as $side => $label) {
            if (isset($by[$side])) {
                $out[] = ['label' => $label, 'side' => $side, 'text' => ($story ? $label.' ' : '').implode(', or if ', $by[$side])];
            }
        }

        return $out;
    }

    private function lower(string $t): string
    {
        return preg_match('/^[A-Z][a-z]/', $t) ? lcfirst($t) : $t;
    }

    private function sentence(string $t): string
    {
        $t = trim($t);

        return $t === '' || str_ends_with($t, '.') || str_ends_with($t, '.)') ? $t : $t.'.';
    }

    public function text(array $ir): string
    {
        return implode("\n", array_map(fn ($l) => $l['label'].': '.$l['text'], $this->lines($ir)));
    }

    private function block(array $b, ?array $step = null, bool $plain = false): string
    {
        $def = $this->vocabulary->block($b['block']);
        $params = $b['params'] ?? [];
        foreach ($def['params'] as $p => $s) {
            if (! array_key_exists($p, $params) && array_key_exists('default', $s)) {
                $params[$p] = $s['default'];
            }
        }
        if ($plain && isset($def['plain_words'])) {  // builder English (crypto, owner 23 Dec 2026): "15-minute", "the EMA 200"
            $tf = (string) ($params['tf'] ?? '');

            return $this->fill(str_replace('{tf}', $this->vocabulary->all()['timeframe_words'][$tf] ?? $tf, $def['plain_words']), $def, $params, $step).$this->when($def['plain_words'], $step);
        }

        return $this->fill($def['words'], $def, $params, $step).$this->when($def['words'], $step);
    }

    /** A start step's own window when its words do not say it (29 Dec 2026, video 84: a level start "in London" read
     *  without London): ", during London (…)" or ", between 08:00–09:00 …". */
    private function when(string $words, ?array $step): string
    {
        $w = $step['window'] ?? null;
        if ($w === null || str_contains($words, '{window}') || (($w['from'] ?? '') === '00:00' && in_array($w['to'] ?? '', ['23:59', '24:00'], true))) {
            return '';  // no window, or one that is the whole day
        }

        return isset($step['window']['session']) ? ', during '.$this->window($step) : ', between '.$this->window($step);
    }

    private function fill(string $tpl, array $def, array $params, ?array $step): string
    {
        $tpl = preg_replace_callback('/\{(\w+)\?([^{}]*(?:\{\w+\}[^{}]*)*)\}/', function ($m) use ($params) {
            $v = $params[$m[1]] ?? null;

            return ($v === null || $v === false || $v === 0 || $v === 0.0 || $v === '') ? '' : $m[2];
        }, $tpl);

        return preg_replace_callback('/\{(\w+)\}/', function ($m) use ($def, $params, $step) {
            if ($m[1] === 'window') {
                return $this->window($step);
            }

            return $this->value($def, $m[1], $params, $step);
        }, $tpl);
    }

    /** @param  list<string>  $items */
    private function levelList(array $items): string
    {
        $levels = array_map(fn ($x) => MarkCatalog::levelWords((string) $x), $items);

        return $levels === [] ? '' : '. Levels: '.(count($levels) > 1 ? implode(', ', array_slice($levels, 0, -1)).' and '.end($levels) : $levels[0]);
    }

    private function value(array $def, string $p, array $params, ?array $step): string
    {
        $s = $def['params'][$p] ?? ['type' => 'text'];
        $v = $params[$p] ?? null;
        if ($v === null) {
            return '';
        }

        if ($p === 'at' && $v === 'line' && in_array('level', array_column($this->steps, 'block'), true)) {
            return 'the level';  // the stop at a "Level" start's own price
        }
        if ($p === 'at' && $v === 'line' && in_array('structure', array_column($this->steps, 'block'), true)) {
            return 'the broken high or low';
        }

        if ($p === 'at' && $v === 'line' && in_array('zone', array_column($this->steps, 'block'), true)) {
            return 'the far edge of the zone';
        }
        if ($p === 'at' && $v === 'swing' && in_array('candle_shape', array_column($this->steps, 'block'), true)) {
            return 'the far end of the candle shape';
        }

        if ($p === 'minutes' && ($s['unit'] ?? null) === 'minutes') {
            return OpenFor::words((int) $v);
        }

        return match ($s['type']) {
            'timeframe' => $this->tf($v),
            'timeframes' => implode(' + ', array_map(fn ($t) => $this->tf($t), $v)),
            'bool' => $v ? 'yes' : 'no',
            'enum' => isset($s['words'][$v]) ? $this->fill($s['words'][$v], $def, $params, $step) : str_replace('_', ' ', $v),
            'enums' => implode(' or ', array_map(fn ($x) => $s['words'][$x] ?? str_replace('_', ' ', $x), $v)),
            'ref' => $this->refName($v),
            'level' => $v === 'signal_candle' ? 'the signal candle\'s high (buy) or low (sell)' : $this->refName($v),
            'marks' => $this->marks($v),
            'time' => $v.' '.$this->zone.\App\Domain\MarketData\Sessions\SessionCatalog::inIst((string) $v, null, $this->tzName),
            default => is_float($v) ? rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') : (string) $v,
        };
    }

    private function window(?array $step): string
    {
        if (isset($step['window']['session'])) {
            return \App\Domain\MarketData\Sessions\SessionCatalog::words($step['window'], $this->tzName);
        }
        if (isset($step['window'])) {
            return $step['window']['from'].'–'.$step['window']['to'].' '.$this->zone.\App\Domain\MarketData\Sessions\SessionCatalog::inIst($step['window']['from'], $step['window']['to'], $this->tzName);
        }
        if (isset($step['within_bars'])) {
            return 'the next '.$step['within_bars'].' candles';
        }

        return 'any time';
    }

    private function refName(string $ref): string
    {
        if (str_starts_with($ref, 'lvl:')) {
            return LevelRegistry::words($ref);
        }
        [$id, $out] = array_pad(explode('.', $ref, 2), 2, null);
        if (($this->steps[$id]['block'] ?? '') === 'marks') {  // SB-4: any marked level, then the one that was used
            $n = $this->steps[$id]['n'];

            return $out === null ? "any level marked in step {$n}"
                : 'the '.match ($out) {
                    'far' => 'far side',
                    'near' => 'near side',
                    default => str_replace('_', ' ', $out),
                }." of the marked level that step used (step {$n})";
        }
        $name = $this->stepName($id);

        return match (true) {  // "the far side of the candle pair (step 1)", not "the candle pair (step 1)'s far" (30 Dec 2026)
            $out === null => $name,
            in_array($out, ['far', 'near'], true) => "the {$out} side of ".lcfirst($name),
            default => $name."'s ".str_replace('_', ' ', $out),
        };
    }

    /** "the Pre-Tokyo range (Globex range) (now 18:00–19:00 New York = 04:30–05:30 IST) and the previous trading day" */
    private function marks(array $items): string
    {
        $words = array_map(fn ($x) => MarkCatalog::words((string) $x, $this->tzName), $items);

        return count($words) > 1 ? implode(', ', array_slice($words, 0, -1)).' and '.end($words) : ($words[0] ?? '');
    }

    private function stepName(string $id): string
    {
        $s = $this->steps[$id] ?? null;

        return $s === null ? $id : 'the '.mb_strtolower($s['label']).' (step '.$s['n'].')';
    }

    private function tf(string $tf): string
    {
        return strtoupper($tf);
    }

    public function dayLimits(array $d): string
    {
        $parts = [];
        if (isset($d['after_losses']['count'], $d['after_losses']['tf'])) {
            $n = $d['after_losses']['count'];
            $parts[] = 'after '.$n.' losing '.($n === 1 ? 'trade' : 'trades').' the steps use '.$this->tf($d['after_losses']['tf']).' candles for the rest of the day';
        }
        if (isset($d['max_consecutive_losses'])) {
            $parts[] = 'no new trade after '.$d['max_consecutive_losses'].' losses in a row';
        }
        if (isset($d['max_losses'])) {
            $parts[] = 'no new trade after '.$d['max_losses'].' losing '.($d['max_losses'] === 1 ? 'trade' : 'trades').' that day';
        }
        if (isset($d['max_loss_r'])) {  // owner 29 Dec 2026: "Lost 3 × your risk today"
            $parts[] = 'no new trade once the day\'s trades have lost '.self::num((float) $d['max_loss_r']).' × the risk of one trade after charges';
        }
        if (isset($d['max_wins'])) {  // owner 29 Dec 2026 (video 84: "once 1:2 is hit, no more trades")
            $parts[] = 'no new trade after '.$d['max_wins'].' winning '.($d['max_wins'] === 1 ? 'trade' : 'trades').' that day';
        }
        if (($d['same_side'] ?? false) === true) {  // owner's video 2 (30 Dec 2026): re-enter after a stop, the same way
            $parts[] = 'a later trade that day only the way the first one went';
        }
        if (isset($d['wait_after_stop_min'])) {
            $parts[] = 'no new start within '.$d['wait_after_stop_min'].' minutes of a stop-out';
        }
        if (isset($d['skip_expiry'])) {
            $parts[] = 'no trade on the '.($d['skip_expiry'] === 'month' ? 'monthly' : 'weekly').' expiry day';
        }

        return ucfirst(implode('; ', $parts));
    }

    public function days(array $days): string
    {
        $d = array_values(array_intersect(array_keys(self::DAYS), $days));
        if ($d === ['mon', 'tue', 'wed', 'thu', 'fri']) {
            return 'Mon–Fri';
        }
        if (count($d) === 7) {
            return 'every day';
        }

        return implode(', ', array_map(fn ($x) => self::DAYS[$x], $d));
    }

    private function unlabelled(string $label, string $text): string
    {
        return str_starts_with($text, $label.': ') ? ucfirst(substr($text, strlen($label) + 2)) : $text;
    }
}
