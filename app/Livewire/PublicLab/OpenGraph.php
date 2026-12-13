<?php

namespace App\Livewire\PublicLab;

use App\Domain\PublicLab\DTOs\LabStrategyPage;

/** Link-preview tags for a strategy (owner 12 Dec 2026: a shared link shows the strategy's cover, not plain text). */
final class OpenGraph
{
    /** @return array{title: string, description: string, url: string, image: ?string} */
    public static function for(LabStrategyPage $page, string $url, ?string $card = null): array
    {
        $badge = LabStrategyPage::badge($page->verdict);
        $crowd = $card === 'crowd' && ! empty($page->cover['crowd']);
        if ($crowd) {
            return [
                'title' => 'I beat the crowd on '.$page->name.' · '.$page->marketName,
                'description' => 'Can you? Guess first, then see the test: '.$page->backtest->trades.' trades, fees included. '.$page->tag->label,
                'url' => $url.'?card=crowd',
                'image' => route('publiclab.cover', ['market' => $page->marketKey, 'id' => $page->id, 'size' => 'crowd']),
            ];
        }

        return [
            'title' => $page->name.' · '.$page->marketName.' · tested on real data',
            'description' => trim(($badge ? $badge['text'].' · ' : '').$page->backtest->trades.' trades, fees included. '.$page->tag->label),
            'url' => $url,
            'image' => $page->cover ? route('publiclab.cover', ['market' => $page->marketKey, 'id' => $page->id, 'size' => 'og']) : null,
        ];
    }
}
