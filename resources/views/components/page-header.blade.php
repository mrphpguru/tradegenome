@props(['title', 'subtitle' => null])

<div class="tg-page-header">
    <div class="tg-page-header__title">
        <h1>{{ $title }}</h1>
        @if ($subtitle)
            <span class="tg-page-header__subtitle">{{ $subtitle }}</span>
        @endif
    </div>
    @isset($actions)
        <div class="tg-page-header__actions">{{ $actions }}</div>
    @endisset
</div>
