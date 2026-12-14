<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Mención de la cuenta en una publicación, un comentario o una historia de otra persona. */
class Mention extends Model
{
    use BelongsToWorkspace;

    public const KIND_CAPTION = 'caption';
    public const KIND_COMMENT = 'comment';
    public const KIND_STORY = 'story';

    protected $fillable = [
        'workspace_id', 'channel_id', 'kind', 'dedupe_key', 'media_id', 'comment_id',
        'message_id', 'contact_id', 'author_username', 'text', 'permalink', 'media_url',
        'mentioned_at', 'raw_payload',
    ];

    protected $casts = [
        'mentioned_at' => 'datetime',
        'raw_payload' => 'array',
    ];

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /** Forma pública: la usan la API (`GET /mentions`) y el evento `mention.received`. */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'object' => 'mention',
            'channel_id' => $this->channel_id,
            'kind' => $this->kind,
            'media_id' => $this->media_id,
            'comment_id' => $this->comment_id,
            'message_id' => $this->message_id,
            'contact_id' => $this->contact_id,
            'author' => $this->author_username ? ['username' => $this->author_username] : null,
            'text' => $this->text,
            'permalink' => $this->permalink,
            'media_url' => $this->media_url,
            'mentioned_at' => $this->mentioned_at->toIso8601String(),
        ];
    }
}
