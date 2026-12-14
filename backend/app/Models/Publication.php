<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Publicación creada por API en Instagram. */
class Publication extends Model
{
    use BelongsToWorkspace;

    public const TYPE_IMAGE = 'image';
    public const TYPE_CAROUSEL = 'carousel';
    public const TYPE_REEL = 'reel';
    public const TYPE_STORY = 'story';
    public const TYPES = [self::TYPE_IMAGE, self::TYPE_CAROUSEL, self::TYPE_REEL, self::TYPE_STORY];

    public const STATUS_QUEUED = 'queued';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'workspace_id', 'channel_id', 'type', 'caption', 'items', 'share_to_feed', 'client_reference',
        'status', 'container_id', 'media_id', 'permalink', 'error_code', 'error_message',
        'error_retries', 'processing_started_at', 'published_at',
    ];

    protected $casts = [
        'items' => 'array',
        'share_to_feed' => 'boolean',
        'processing_started_at' => 'datetime',
        'published_at' => 'datetime',
    ];

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_PUBLISHED, self::STATUS_FAILED], true);
    }

    /** Forma pública: la usan la API y los eventos media.published / media.publish_failed. */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'object' => 'publication',
            'channel_id' => $this->channel_id,
            'type' => $this->type,
            'caption' => $this->caption,
            'media' => collect($this->items)->map(fn (array $i) => ['type' => $i['type'], 'url' => $i['url']])->values()->all(),
            'share_to_feed' => $this->type === self::TYPE_REEL ? $this->share_to_feed : null,
            'client_reference' => $this->client_reference,
            'status' => $this->status,
            'media_id' => $this->media_id,
            'permalink' => $this->permalink,
            'error' => $this->error_code ? ['code' => $this->error_code, 'message' => $this->error_message] : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'published_at' => $this->published_at?->toIso8601String(),
        ];
    }
}
