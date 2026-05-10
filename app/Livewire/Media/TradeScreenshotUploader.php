<?php

namespace App\Livewire\Media;

use App\Domain\Media\DTOs\ScreenshotUploadData;
use App\Domain\Media\Models\TradeScreenshot;
use App\Domain\Media\Services\TradeScreenshotService;
use App\Domain\Trades\Models\Trade;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

class TradeScreenshotUploader extends Component
{
    use WithFileUploads;

    #[Locked]
    public int $tradeId;

    public $upload = null;
    public ?string $caption = null;

    public function mount(Trade $trade): void
    {
        $this->tradeId = $trade->id;
    }

    protected function rules(): array
    {
        return [
            'upload'  => ['required', 'image', 'max:5120', 'mimes:jpg,jpeg,png,webp'],
            'caption' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function save(TradeScreenshotService $service): void
    {
        $this->validate();

        $service->upload(new ScreenshotUploadData(
            tradeId: $this->tradeId,
            userId:  auth()->id(),
            file:    $this->upload,
            caption: $this->caption ?: null,
        ));

        $this->reset(['upload', 'caption']);
        $this->dispatch('screenshot-uploaded');
    }

    public function delete(int $screenshotId, TradeScreenshotService $service): void
    {
        $screenshot = TradeScreenshot::query()
            ->where('id', $screenshotId)
            ->where('trade_id', $this->tradeId)
            ->where('user_id', auth()->id())
            ->firstOrFail();

        $service->delete($screenshot);
        $this->dispatch('screenshot-deleted');
    }

    public function render()
    {
        return view('livewire.media.trade-screenshot-uploader', [
            'screenshots' => TradeScreenshot::query()
                ->where('trade_id', $this->tradeId)
                ->orderByDesc('created_at')
                ->get(),
        ]);
    }
}
