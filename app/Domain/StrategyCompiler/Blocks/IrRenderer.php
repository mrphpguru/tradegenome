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

    public function __construct(private readonly Vocabulary $vocabulary)
    {
    }

    /**
     * @return list<array{part: string, label: string, text: string}>
     */
    public function lines(array $ir): array
    {
        $this->zone = str_replace('_', ' ', substr((string) strrchr('/'.$ir['tz'], '/'), 1));
        $this->steps = [];
        foreach ($ir['setup'] as $i => $step) {
            $def = $this->vocabulary->block($step['block']);
            $this->steps[$step['id']] = ['label' => $def['label'], 'n' => $i + 1];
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
                    default => 'direction from '.$this->stepName((string) ($ir['direction_from'] ?? '')),
                }),
        ]];
        foreach ($ir['setup'] as $i => $step) {
            $out[] = ['part' => 'setup', 'label' => 'Step '.($i + 1), 'text' => $this->block($step, $step)];
        }
        foreach (['entry', 'stop', 'target'] as $part) {
            $out[] = ['part' => $part, 'label' => ucfirst($part), 'text' => $this->unlabelled(ucfirst($part), $this->block($ir[$part]))];
        }
        foreach (['manage', 'exit'] as $part) {
            foreach ($ir[$part] ?? [] as $b) {
                $out[] = ['part' => $part, 'label' => ucfirst($part), 'text' => $this->unlabelled(ucfirst($part), $this->block($b))];
            }
        }

        return $out;
    }

    public function text(array $ir): string
    {
        return implode("\n", array_map(fn ($l) => $l['label'].': '.$l['text'], $this->lines($ir)));
    }

    private function block(array $b, ?array $step = null): string
    {
        $def = $this->vocabulary->block($b['block']);
        $params = $b['params'] ?? [];
        foreach ($def['params'] as $p => $s) {
            if (! array_key_exists($p, $params) && array_key_exists('default', $s)) {
                $params[$p] = $s['default'];
            }
        }

        return $this->fill($def['words'], $def, $params, $step);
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

    private function value(array $def, string $p, array $params, ?array $step): string
    {
        $s = $def['params'][$p] ?? ['type' => 'text'];
        $v = $params[$p] ?? null;
        if ($v === null) {
            return '';
        }

        return match ($s['type']) {
            'timeframe' => $this->tf($v),
            'timeframes' => implode(' + ', array_map(fn ($t) => $this->tf($t), $v)),
            'bool' => $v ? 'yes' : 'no',
            'enum' => isset($s['words'][$v]) ? $this->fill($s['words'][$v], $def, $params, $step) : str_replace('_', ' ', $v),
            'ref' => $this->refName($v),
            'level' => $v === 'signal_candle' ? 'the signal candle\'s high (buy) or low (sell)' : $this->refName($v),
            'time' => $v.' '.$this->zone,
            default => is_float($v) ? rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') : (string) $v,
        };
    }

    private function window(?array $step): string
    {
        if (isset($step['window'])) {
            return $step['window']['from'].'–'.$step['window']['to'].' '.$this->zone;
        }
        if (isset($step['within_bars'])) {
            return 'the next '.$step['within_bars'].' candles';
        }

        return 'any time';
    }

    private function refName(string $ref): string
    {
        [$id, $out] = array_pad(explode('.', $ref, 2), 2, null);
        $name = $this->stepName($id);

        return $out === null ? $name : $name."'s ".str_replace('_', ' ', $out);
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

    private function days(array $days): string
    {
        $d = array_values(array_intersect(array_keys(self::DAYS), $days));
        if ($d === ['mon', 'tue', 'wed', 'thu', 'fri']) {
            return 'Mon–Fri';
        }

        return implode(', ', array_map(fn ($x) => self::DAYS[$x], $d));
    }

    private function unlabelled(string $label, string $text): string
    {
        return str_starts_with($text, $label.': ') ? ucfirst(substr($text, strlen($label) + 2)) : $text;
    }
}
