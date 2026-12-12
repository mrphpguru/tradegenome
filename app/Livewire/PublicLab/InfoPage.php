<?php

namespace App\Livewire\PublicLab;

use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** The lab's plain pages before going public (doc 111 §10): privacy, terms, contact and takedown. Text only. */
#[Layout('layouts.lab')]
class InfoPage extends Component
{
    public const PAGES = ['privacy' => 'Privacy', 'terms' => 'Terms of use', 'contact' => 'Contact and takedown'];

    #[Locked]
    public string $page;

    public function mount(string $page): void
    {
        abort_unless(isset(self::PAGES[$page]), 404);
        $this->page = $page;
    }

    public function render()
    {
        return view('livewire.public-lab.info-'.$this->page, ['title' => self::PAGES[$this->page], 'contact' => config('public_lab.contact_email')])
            ->title(self::PAGES[$this->page].' · TradeGenome Lab');
    }
}
