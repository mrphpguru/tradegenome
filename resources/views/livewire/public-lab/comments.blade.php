<div class="lab-comments">
    <p class="m2">{{ $entryMs ? 'What did you notice in this trade?' : 'What did you notice about these rules?' }} Share what you learned or tried. Buy or sell calls, links, contact details and group invites are removed.</p>
    <form wire:submit="post" class="lab-comment-form">
        <label class="f"><span class="lab-sr">Your comment</span><textarea wire:model="body" rows="3" maxlength="600" placeholder="{{ $entryMs ? 'e.g. the stop was hit by one wick before the move' : 'e.g. I tried this on 5 minutes and the fees ate the wins' }}"></textarea></label>
        @error('body')<div class="lab-err">{{ $message }}</div>@enderror
        <div class="lab-row">
            <label class="f lab-grow"><span class="lab-sr">Name (optional)</span><input type="text" wire:model="name" maxlength="40" placeholder="Name (optional)"></label>
            <button type="submit" class="lab-btn pri">Post</button>
        </div>
    </form>
    @if ($done)<p class="m2" role="status">{{ $done }}</p>@endif

    @forelse ($comments as $c)
        <div class="lab-cm" wire:key="c{{ $c->id }}">
            <b>{{ $c->name ?: 'A visitor' }}</b> <span class="m3">· {{ $c->created_at?->diffForHumans() }}</span>
            <div>{{ $c->body }}</div>
            <div class="lab-row lab-cm-act">
                <button type="button" class="lab-chip" wire:click="mark({{ $c->id }}, 'helpful')" @disabled(in_array($c->id, $marked, true))>👍 Helpful{{ $c->helpful ? ' · '.$c->helpful : '' }}</button>
                <button type="button" class="lab-chip q" wire:click="mark({{ $c->id }}, 'report')" @disabled(in_array($c->id, $marked, true)) title="Report a tip, an ad or abuse">⚑ Report</button>
            </div>
        </div>
    @empty
        <p class="lab-empty">No comments yet. Be the first.</p>
    @endforelse

    @if ($tradeComments->isNotEmpty())
        <h3>On single trades</h3>
        @foreach ($tradeComments as $c)
            <div class="lab-cm" wire:key="t{{ $c->id }}">
                <a href="{{ route('publiclab.trade', ['market' => $market, 'id' => $strategyId, 'entryMs' => $c->entry_ms]) }}">Trade of {{ \Carbon\CarbonImmutable::createFromTimestampMs($c->entry_ms, 'UTC')->timezone('Asia/Kolkata')->format('j M Y, H:i') }} IST</a>
                <div><b>{{ $c->name ?: 'A visitor' }}:</b> {{ $c->body }}</div>
            </div>
        @endforeach
    @endif
</div>
