@props(['class' => ''])

<img src="{{ asset('img/logo.png') }}"
     alt="TradeGenome"
     {{ $attributes->merge(['class' => 'tg-auth-logo '.$class]) }}>
