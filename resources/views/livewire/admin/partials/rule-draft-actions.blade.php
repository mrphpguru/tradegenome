{{-- The next steps of one draft or version: in the header, or under the comparison when the strategy has versions. --}}
<div class="flex w-full flex-wrap gap-2 sm:w-auto">
@if ($draft->archived_at)
    <button type="button" class="{{ $btnMain }} flex-1 sm:flex-none" wire:click="restore({{ $draft->id }})" wire:loading.attr="disabled">Restore</button>
@else
@if ($draft->status->value === 'pending')
    <button type="button" class="{{ $btnMain }} flex-1 sm:flex-none" wire:click="decide('approve')" wire:loading.attr="disabled">✓ Approve</button>
@endif
@if ($open)
    <button type="button" class="{{ $btn }} flex-1 sm:flex-none" wire:click="decide('reject')" wire:confirm="Mark this draft as not testable as written?">Not testable</button>
@elseif ($draft->status->value === 'rejected')
    <button type="button" class="{{ $btn }} flex-1 sm:flex-none" wire:click="reopen">↺ Reopen this draft</button>
@endif
@if ($canBacktest)
    <button type="button" class="{{ $btnMain }} flex-1 sm:flex-none" wire:click="backtest({{ $draft->id }})" wire:loading.attr="disabled">{{ $family ? 'Backtest version '.$family['n'] : 'Run backtest' }}</button>
@endif
@if ($family)
    <a href="{{ route('system.strategy-builder', ['draft' => $draft->id]) }}" class="{{ $canBacktest ? $btn : $btnMain }} flex-1 sm:flex-none" wire:navigate>Change version {{ $family['n'] }}</a>
@endif
@if ($better)
    <a href="{{ route('system.strategy-search', ['draft' => $draft->id]) }}" class="{{ $btn }} flex-1 sm:flex-none" wire:navigate>{{ $better }}</a>
@endif
@if ($canPaper)
    <button type="button" class="{{ $family ? $btn : $btnMain }} flex-1 sm:flex-none" wire:click="paper('{{ $canPaper }}', true)" wire:loading.attr="disabled">{{ $family ? 'Send version '.$family['n'].' to paper' : 'Start paper' }}</button>
@endif
@if ($draft->status->value !== 'rejected' && ! $family)
    <a href="{{ route('system.strategy-builder', ['draft' => $draft->id]) }}" class="{{ $draft->status->value === 'needs_person' ? $btnMain : $btn }} flex-1 sm:flex-none" wire:navigate>Change in the builder</a>
@endif
@endif
</div>
@if ($examFailed)
    <p class="w-full rounded-lg bg-slate-100 px-3 py-2 text-sm text-slate-700">Did not pass the final exam. On {{ \App\Domain\PublicLab\Support\SearchReport::range($examFailed['from'], $examFailed['to']) }}, days no search had seen before, it made {{ \App\Domain\PublicLab\Support\RuleDraftList::money((float) $examFailed['net'], '₹', true) }} and version {{ $examFailed['version'] }} made {{ \App\Domain\PublicLab\Support\RuleDraftList::money((float) $examFailed['base'], '₹', true) }}.</p>
@endif
