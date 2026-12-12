<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Enums\LabCommentStatus;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/** The owner's review of public lab comments (doc 111 §3.2 / §6): reported ones first; show, hide or remove. */
#[Layout('components.app-layout')]
class LabComments extends Component
{
    #[Url]
    public string $status = 'hidden';

    public function setStatus(int $id, string $to, LabEngagementRepository $lab): void
    {
        $lab->setCommentStatus($id, LabCommentStatus::from($to));
    }

    public function render(LabEngagementRepository $lab)
    {
        $status = LabCommentStatus::tryFrom($this->status)?->value;

        return view('livewire.admin.lab-comments', ['comments' => $lab->commentsForReview($status), 'statuses' => LabCommentStatus::cases()]);
    }
}
