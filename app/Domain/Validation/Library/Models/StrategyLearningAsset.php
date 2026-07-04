<?php

namespace App\Domain\Validation\Library\Models;

use App\Domain\Validation\Library\Enums\LearningSection;
use App\Domain\Validation\Library\Enums\MediaType;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * One educational media asset attached to a house catalog entry (Strategy Library V2). Metadata
 * only — the bytes live on a Storage disk. Follows the Evidence model's shape (disk/path/mime/size),
 * so swapping the disk to S3 is a config change with no code impact.
 */
class StrategyLearningAsset extends Model
{
    protected $fillable = [
        'strategy_definition_id', 'type', 'section', 'disk', 'path', 'original_name',
        'mime_type', 'size_bytes', 'url', 'title', 'caption', 'alt',
        'display_order', 'published', 'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'type' => MediaType::class,
            'section' => LearningSection::class,
            'size_bytes' => 'integer',
            'display_order' => 'integer',
            'published' => 'boolean',
        ];
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(StrategyDefinition::class, 'strategy_definition_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** The browser-facing URL — a Storage URL for an upload, the stored URL for an embed. */
    public function src(): ?string
    {
        if ($this->type === MediaType::Youtube) {
            return $this->url;
        }

        return $this->path !== null ? Storage::disk($this->disk ?? 'public')->url($this->path) : $this->url;
    }

    /** The embeddable player URL for a YouTube link (accepts watch / youtu.be / embed forms). */
    public function youtubeEmbedUrl(): ?string
    {
        if ($this->type !== MediaType::Youtube || $this->url === null) {
            return null;
        }

        if (preg_match('~(?:youtu\.be/|v=|embed/|shorts/)([A-Za-z0-9_-]{11})~', $this->url, $m) === 1) {
            return 'https://www.youtube.com/embed/'.$m[1];
        }

        return $this->url;
    }

    public function humanSize(): ?string
    {
        if ($this->size_bytes === null) {
            return null;
        }
        $mb = $this->size_bytes / 1_048_576;

        return $mb >= 1 ? number_format($mb, 1).' MB' : max(1, (int) round($this->size_bytes / 1024)).' KB';
    }
}
