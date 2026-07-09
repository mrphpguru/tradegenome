<?php

namespace App\Livewire\Library;

use App\Domain\Validation\Library\Catalog\CatalogQuery;
use App\Domain\Validation\Library\DTOs\LibraryEntry;
use App\Domain\Validation\Library\Enums\LibraryTier;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Strategy Library — Index (the shelf). Read-only catalog of house strategies, each shown with its
 * COMPUTED tier badge (docs/strategy-lab/strategy-factory/05_UX_SURFACES.md §2). Descriptive only —
 * no performance numbers in P1 (A→B; reference backtests land in P4). Filters read the profile.
 */
class StrategyLibraryIndex extends Component
{
    #[Url]
    public string $category = '';

    #[Url]
    public string $family = '';

    #[Url]
    public string $difficulty = '';

    #[Url]
    public bool $deployableOnly = false;

    #[Url]
    public string $search = '';

    public function clearFilters(): void
    {
        $this->reset('category', 'family', 'difficulty', 'deployableOnly', 'search');
    }

    public function render(CatalogQuery $catalog)
    {
        $all = $catalog->all();

        $filtered = $catalog->all([
            'category' => $this->category,
            'family' => $this->family,
            'difficulty' => $this->difficulty,
            'deployableOnly' => $this->deployableOnly,
            'search' => $this->search,
        ]);

        return view('livewire.library.strategy-library-index', [
            'groups' => $filtered->groupBy(fn (LibraryEntry $e) => $e->profile->category)->sortKeys(),
            'categories' => $all->map(fn (LibraryEntry $e) => $e->profile->category)->unique()->sort()->values(),
            'stats' => [
                'total' => $all->count(),
                'deployable' => $all->where('tier', LibraryTier::Deployable)->count(),
                'reference' => $all->where('tier', LibraryTier::Reference)->count(),
                'encyclopedia' => $all->where('tier', LibraryTier::Encyclopedia)->count(),
            ],
            'shown' => $filtered->count(),
        ]);
    }
}
