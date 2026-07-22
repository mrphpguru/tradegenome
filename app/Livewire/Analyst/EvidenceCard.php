<?php

namespace App\Livewire\Analyst;

use App\Domain\Analyst\Evidence\Card\EvidenceCardComposer;
use App\Domain\Analyst\Evidence\Contracts\EvidenceQuery;
use App\Domain\Analyst\Evidence\Contracts\EvidenceReadLog;
use App\Domain\Analyst\Evidence\Contracts\StalenessWatch;
use App\Domain\Analyst\Evidence\Services\SignatureLogger;
use App\Domain\Analyst\Evidence\Support\ChainReader;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The Evidence Card — docs/option-chain-int-analyst/EVIDENCE_CARD.md.
 *
 * "Can the market realistically reach this strike before expiry?" The card never answers it.
 *
 * The card is a READING AT A MOMENT, not a live tile: it compiles at $readAt and then stays put,
 * because it is what the trader saw. Only the invitation re-evaluates on a slow poll — which is
 * exactly the model, since the invitation's whole job is to say that reading may no longer be
 * current. A card that flickered would pull the trader back into watching the chain, which is the
 * behaviour the product exists to stop.
 *
 * This component computes nothing. It renders statements the domain generated.
 */
#[Layout('components.app-layout')]
class EvidenceCard extends Component
{
    public string $underlying = 'NIFTY';

    public string $expiry = '';

    public ?float $strike = null;

    public string $right = 'CE';

    /**
     * The session being read, as a date. Empty = live (read at this moment). Set it to a past date
     * and the card reads that session instead — which needs no separate code path, because the
     * compiler is time-parameterised: replay is the same EvidenceQuery with a different asOf.
     */
    public string $session = '';

    /** The moment this reading was taken. The card is frozen here until the subject changes. */
    public ?string $readAt = null;

    public function mount(): void
    {
        if ($this->expiry === '') {
            $this->expiry = $this->nearestExpiry() ?? '';
        }

        // Open on the most recent session that actually has captures. Defaulting to Live is honest
        // but useless outside market hours — six "Not known" lines on a weekend tell the trader
        // nothing he didn't know. Live is still one click away in the picker.
        if ($this->session === '' && ! $this->hasCapturesToday()) {
            $this->session = $this->sessions()[0] ?? '';
        }

        $this->takeReading();
    }

    private function hasCapturesToday(): bool
    {
        return OptionChainCapture::query()
            ->where('underlying', $this->underlying)
            ->whereDate('captured_at', CarbonImmutable::now('Asia/Kolkata')->toDateString())
            ->exists();
    }

    public function updatedSession(): void
    {
        $this->takeReading();
    }

    public function updatedUnderlying(): void
    {
        $this->expiry = $this->nearestExpiry() ?? '';
        $this->strike = null;
        $this->resolveSession();
    }

    public function updatedExpiry(): void
    {
        $this->strike = null;
        $this->resolveSession();
    }

    /** A new subject may have no captures today — fall back to its most recent session. */
    private function resolveSession(): void
    {
        $this->session = $this->hasCapturesToday() ? '' : ($this->sessions()[0] ?? '');
        $this->readAt = null;
    }

    public function updatedStrike(): void
    {
        $this->takeReading();
    }

    public function updatedRight(): void
    {
        $this->takeReading();
    }

    /** Accepting an invitation re-subjects the card and takes a fresh reading, which extinguishes it. */
    public function openSubject(string $underlying, string $expiry, float $strike, string $right): void
    {
        $this->underlying = $underlying;
        $this->expiry = $expiry;
        $this->strike = $strike;
        $this->right = $right;
        $this->takeReading();
    }

    /** Re-reading moves the baseline — that is why repeats cannot occur. */
    public function reread(): void
    {
        $this->takeReading();
    }

    /**
     * A reading is taken at a moment. Live = now; a chosen session = its last captured minute, so
     * the card shows that session as it stood at the bell rather than an arbitrary midnight.
     */
    private function takeReading(): void
    {
        if ($this->session === '') {
            $this->readAt = CarbonImmutable::now()->toIso8601String();

            return;
        }

        $last = OptionChainCapture::query()
            ->where('underlying', $this->underlying)
            ->whereDate('captured_at', $this->session)
            ->when($this->expiry !== '', fn ($q) => $q->whereDate('expiry_date', $this->expiry))
            ->max('captured_at');

        $this->readAt = $last !== null
            ? CarbonImmutable::parse($last)->toIso8601String()
            : CarbonImmutable::parse($this->session, 'Asia/Kolkata')->endOfDay()->toIso8601String();
    }

    /** Sessions with captures for this underlying + expiry — the replay picker. */
    public function sessions(): array
    {
        if ($this->expiry === '') {
            return [];
        }

        return OptionChainCapture::query()
            ->where('underlying', $this->underlying)
            ->whereDate('expiry_date', $this->expiry)
            ->selectRaw('DATE(captured_at) as d')
            ->distinct()
            ->orderByDesc('d')
            ->pluck('d')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->all();
    }

    private function subject(): ?EvidenceSubject
    {
        if ($this->expiry === '' || $this->strike === null) {
            return null;
        }

        return EvidenceSubject::make($this->underlying, $this->expiry, $this->strike, $this->right);
    }

    public function underlyings(): array
    {
        return OptionChainCapture::query()->distinct()->orderBy('underlying')->pluck('underlying')->all();
    }

    public function expiries(): array
    {
        return OptionChainCapture::query()
            ->where('underlying', $this->underlying)
            ->distinct()
            ->orderBy('expiry_date')
            ->pluck('expiry_date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->all();
    }

    /**
     * Strikes actually captured on the board the card is reading, each marked with whether it
     * carries top-rank OI on the chosen side and whether it sits above or below spot.
     *
     * This is orientation, not suggestion: it shows the same terrain the Structure line already
     * states and the heatmap already surfaces, so the trader isn't picking from a bare list of
     * numbers. Nothing here ranks strikes, scores them, or marks one as worth selling.
     *
     * @return array{spot: float|null, rows: list<array{strike: float, isWall: bool, aboveSpot: bool}>}
     */
    public function strikes(): array
    {
        $capture = $this->boardCapture();

        if ($capture === null) {
            return ['spot' => null, 'rows' => []];
        }

        $rows = DB::table('option_chain_strikes')
            ->where('capture_id', $capture->id)
            ->orderBy('strike')
            ->get(['strike', 'ce_oi', 'pe_oi']);

        $field = $this->right === 'CE' ? 'ce_oi' : 'pe_oi';

        $strikes = [];
        foreach ($rows as $row) {
            $strikes[$this->key((float) $row->strike)] = [$field => (int) $row->{$field}];
        }

        $walls = array_column(ChainReader::topStrikes($strikes, $field, ChainReader::WALL_RANK), 'strike');
        $spot = $capture->future_ref !== null ? (float) $capture->future_ref : null;

        return [
            'spot' => $spot,
            'rows' => $rows->map(fn ($row) => [
                'strike' => (float) $row->strike,
                'isWall' => in_array((float) $row->strike, $walls, true),
                'aboveSpot' => $spot !== null && (float) $row->strike > $spot,
            ])->all(),
        ];
    }

    /** The capture the card is reading — so the picker never shows a different board than the card. */
    private function boardCapture(): ?OptionChainCapture
    {
        if ($this->expiry === '') {
            return null;
        }

        return OptionChainCapture::query()
            ->where('underlying', $this->underlying)
            ->whereDate('expiry_date', $this->expiry)
            ->when($this->readAt !== null, fn ($q) => $q->where('captured_at', '<=', CarbonImmutable::parse($this->readAt)))
            ->orderByDesc('captured_at')
            ->first(['id', 'future_ref']);
    }

    private function key(float $strike): string
    {
        return rtrim(rtrim(number_format($strike, 2, '.', ''), '0'), '.');
    }

    private function nearestExpiry(): ?string
    {
        $expiry = OptionChainCapture::query()
            ->where('underlying', $this->underlying)
            ->orderByDesc('captured_at')
            ->value('expiry_date');

        return $expiry !== null ? CarbonImmutable::parse($expiry)->toDateString() : null;
    }

    public function render(
        EvidenceQuery $evidence,
        EvidenceCardComposer $composer,
        EvidenceReadLog $readLog,
        StalenessWatch $staleness,
        SignatureLogger $logger,
    ) {
        $subject = $this->subject();
        $lines = [];
        $snapshot = null;

        if ($subject !== null && $this->readAt !== null) {
            $asOf = CarbonImmutable::parse($this->readAt);
            $snapshot = $evidence->for($subject, $asOf);
            $lines = $composer->compose($snapshot);

            // Record the reading exactly once per reading moment — this is the baseline everything
            // downstream compares against. Not recorded on poll, or nothing would ever go stale.
            if (! $this->hasRecorded($readLog, $subject, $asOf)) {
                $readLog->record(auth()->id(), $snapshot, $asOf);
            }

            if (config('evidence.log_signatures')) {
                $logger->record($snapshot);
            }
        }

        return view('livewire.analyst.evidence-card', [
            'subject' => $subject,
            'snapshot' => $snapshot,
            'lines' => $lines,
            'underlyings' => $this->underlyings(),
            'expiries' => $this->expiries(),
            'strikes' => $this->strikes(),
            'sessions' => $this->sessions(),
            'invitation' => auth()->check()
                ? $staleness->invitationFor(auth()->id(), CarbonImmutable::now())
                : null,
        ]);
    }

    private function hasRecorded(EvidenceReadLog $readLog, EvidenceSubject $subject, CarbonImmutable $asOf): bool
    {
        $latest = $readLog->latestFor(auth()->id(), $subject);

        return $latest !== null && $latest->readAt->equalTo($asOf);
    }
}
