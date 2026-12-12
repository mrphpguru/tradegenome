<?php

namespace App\Livewire\PublicLab;

use App\Domain\PublicLab\DTOs\LabStrategyPage;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "The rule in pictures" (owner 12 Dec 2026): a strategy's rule told with real past trades in rule order, its rule
 * sentence under each picture, then one win beside one stop-out. A swipe story on a phone, two columns on wide space.
 */
#[Layout('layouts.lab')]
class StrategyPictures extends Component
{
    #[Locked]
    public string $market;

    #[Locked]
    public string $strategyId;

    public function mount(string $market, string $id, LabSnapshotRepository $snapshots): void
    {
        $page = $snapshots->strategy($id, $market) ?? abort(404);
        abort_if($page->gallery === [], 404);
        $this->market = $market;
        $this->strategyId = $id;
    }

    public function render()
    {
        $page = $this->page();

        return view('livewire.public-lab.strategy-pictures', ['page' => $page, 'story' => $page->pictureStory()])
            ->title($page->name.' in pictures · '.$page->marketName.' · TradeGenome Lab')
            ->layoutData(['og' => OpenGraph::for($page, route('publiclab.pictures', ['market' => $page->marketKey, 'id' => $page->id]))]);
    }

    private function page(): LabStrategyPage
    {
        return app(LabSnapshotRepository::class)->strategy($this->strategyId, $this->market) ?? abort(404);
    }
}
