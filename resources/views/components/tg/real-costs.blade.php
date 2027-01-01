{{-- cost-1 (owner 1 Jan 2027): the same trades with real costs (spread by the hour + slippage by order type), beside a
     result priced the older way. Since real costs became the default (owner 1 Jan 2027, config/costs.json model real) a new
     result is priced so itself and has no real_costs; this line shows only on results made before. $result = a test run's result. --}}
@props(['result' => []])
@php
    $real = $result['real_costs'] ?? ($result['test']['real_costs'] ?? null);
    $now = isset($result['net_r']) ? (float) $result['net_r'] : null;
    $r = fn ($v) => ($v < 0 ? '−' : '+').number_format(abs((float) $v), 1).'R';
@endphp
@if ($real && isset($real['net_r']) && ($real['trades'] ?? 0) > 0)
    <p {{ $attributes->merge(['class' => 'text-sm text-slate-600']) }}>
        <b class="font-semibold text-slate-800">With real costs: {{ $r($real['net_r']) }}</b> on {{ $real['trades'] }} trades
        @if ($now !== null)(shown above: {{ $r($now) }})@endif. Real costs add the bid-ask spread of that hour and slippage by order type:
        a stop or market fill pays half the spread and slips into the minute's move, a target waits as a limit and pays neither.
    </p>
@endif
