<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Services\BuilderJobs;
use Livewire\Component;

/**
 * Start from a video (SB-3 §4f, owner 16 Dec 2026): a YouTube link is drafted now by Sentinel's builder job (the same
 * Gemini draft as `publiclab draft`, 5 a day) and the new draft opens in the builder. Its own component, so its waiting
 * never redraws the form.
 */
class BuilderVideo extends Component
{
    public const A_DAY = 5;

    public string $url = '';

    public ?string $job = null;

    public string $note = '';

    public function mount(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin() === true, 403);
    }

    public static function youtubeId(string $url): ?string
    {
        return preg_match('~(?:youtu\.be/|youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|live/|embed/))([A-Za-z0-9_-]{11})~', trim($url), $m) ? $m[1] : null;
    }

    public static function left(): int
    {
        $today = now('Asia/Kolkata')->startOfDay()->utc();

        return max(0, self::A_DAY - LabRuleDraft::query()->where('created_at', '>=', $today)->where('model', '!=', 'builder')->count());
    }

    public function read(BuilderJobs $jobs): void
    {
        $id = self::youtubeId($this->url);
        if ($id === null) {
            $this->note = 'That is not a YouTube video link.';

            return;
        }
        if (self::left() <= 0) {
            $this->note = 'Today\'s '.self::A_DAY.' video drafts are used. Try again tomorrow.';

            return;
        }
        $this->job = $jobs->video('https://www.youtube.com/watch?v='.$id, (int) auth()->id());
        $this->note = $this->job ? 'Reading the video… about 2 minutes. You can keep building meanwhile.' : 'Sentinel can\'t be reached right now.';
    }

    public function tick(BuilderJobs $jobs): void
    {
        if ($this->job === null || ($r = $jobs->result($this->job)) === null || $r['ok'] === null) {
            return;
        }
        $this->job = null;
        if ($r['ok'] && ! empty($r['draft_id'])) {
            $this->redirectRoute('system.strategy-builder', ['draft' => $r['draft_id']]);

            return;
        }
        $this->note = 'The video could not be drafted: '.($r['why'] ?? 'no answer').'.';
    }

    public function render()
    {
        return view('livewire.admin.builder-video', ['left' => self::left()]);
    }
}
