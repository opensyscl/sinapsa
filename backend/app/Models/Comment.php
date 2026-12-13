<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Comentario de una publicación o reel de Instagram (ver migración create_comments_table).
 */
class Comment extends Model
{
    use BelongsToWorkspace;

    public const DIRECTION_INBOUND = 'inbound';
    public const DIRECTION_OUTBOUND = 'outbound';

    public const STATUS_RECEIVED = 'received';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    /** Instagram solo deja responder por privado una vez y dentro de 7 días */
    public const PRIVATE_REPLY_WINDOW_DAYS = 7;

    protected $fillable = [
        'workspace_id', 'channel_id', 'parent_id', 'direction',
        'external_id', 'parent_external_id', 'media_id', 'media_type',
        'author_external_id', 'author_username', 'text',
        'status', 'hidden_at', 'deleted_at',
        'private_reply_status', 'private_reply_text', 'private_reply_message_id', 'private_reply_at',
        'error_code', 'error_message', 'commented_at', 'raw_payload',
    ];

    protected $casts = [
        'hidden_at' => 'datetime',
        'deleted_at' => 'datetime',
        'private_reply_at' => 'datetime',
        'commented_at' => 'datetime',
        'raw_payload' => 'array',
    ];

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    public function privateReplyWindowOpen(): bool
    {
        $since = $this->commented_at ?? $this->created_at;

        return $since !== null && $since->gt(now()->subDays(self::PRIVATE_REPLY_WINDOW_DAYS));
    }
}
