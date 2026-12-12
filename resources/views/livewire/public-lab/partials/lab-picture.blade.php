@php
    $src = fn ($f) => route('publiclab.picture', ['market' => $page->marketKey, 'id' => $page->id, 'file' => basename($f)]);
    $play = route('publiclab.trade', ['market' => $page->marketKey, 'id' => $page->id, 'entryMs' => $g['entry_ms'], 'at' => $g['at_ms'] ?? null]);
    $heading = \App\Domain\PublicLab\DTOs\LabStrategyPage::RULE_PARTS[$g['part']] ?? ucfirst($g['part']);
    $data = json_encode(['light' => $src($g['light']), 'dark' => $src($g['dark']), 'caption' => $g['caption'] ?? '', 'title' => $heading, 'play' => $play], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
@endphp
<button type="button" class="lab-pic" data-pic="{{ $data }}">
    <img class="lt" src="{{ $src($g['light']) }}" alt="{{ $g['caption'] ?? $heading }}" loading="lazy" @isset($g['w']) width="{{ $g['w'] }}" height="{{ $g['h'] }}" @endisset>
    <img class="dk" src="{{ $src($g['dark']) }}" alt="{{ $g['caption'] ?? $heading }}" loading="lazy" @isset($g['w']) width="{{ $g['w'] }}" height="{{ $g['h'] }}" @endisset>
    <span>@if ($label ?? false)<b>{{ $heading }}{{ isset($g['result']) ? ' · '.($g['result'] === 'win' ? 'a winning trade' : 'a losing trade') : '' }}</b> @endif{{ $g['caption'] ?? '' }}</span>
</button>
