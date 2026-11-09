@props(['execution'])

{{-- The CoinDCX wallet and the setup the trader tagged (66_TRADE_SETUP_TAG.md). Nothing for a trade without them. --}}
@php
    $wallet = \App\Domain\Execution\Enums\FundingWallet::tryFrom((string) $execution->funding_wallet);
    $setup = \App\Domain\Execution\Enums\SentinelSetup::tryFrom((string) $execution->sentinel_setup);
    $fromBroker = $execution->imported_from === \App\Domain\Execution\Services\BrokerTradeSyncService::SOURCE_COINDCX;
@endphp

@if ($wallet || $setup || $fromBroker)
    <span {{ $attributes->merge(['class' => 'inline-flex flex-wrap items-center gap-1']) }}>
        @if ($wallet)
            <span @class([
                'inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-semibold ring-1',
                'bg-orange-50 text-orange-700 ring-orange-100' => $wallet === \App\Domain\Execution\Enums\FundingWallet::Inr,
                'bg-teal-50 text-teal-700 ring-teal-100' => $wallet === \App\Domain\Execution\Enums\FundingWallet::Usdt,
            ]) title="CoinDCX wallet">{{ $wallet->label() }}</span>
        @endif
        @if ($setup)
            <span class="inline-flex items-center rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700 ring-1 ring-indigo-100"
                  title="Setup tagged on Telegram">{{ $setup->label() }}</span>
        @elseif ($fromBroker)
            <span class="inline-flex items-center rounded bg-slate-50 px-1.5 py-0.5 text-[10px] font-medium text-slate-500 ring-1 ring-slate-200"
                  title="No setup tagged yet: tag it from Telegram with /tag">setup not tagged</span>
        @endif
    </span>
@endif
