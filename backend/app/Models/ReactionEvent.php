<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/** Historial de reacciones: a mensajes directos (kind=message) o a publicaciones (kind=media). */
class ReactionEvent extends Model
{
    use BelongsToWorkspace;

    public const KIND_MESSAGE = 'message';
    public const KIND_MEDIA = 'media';

    protected $fillable = [
        'workspace_id', 'channel_id', 'kind',
        'message_id', 'contact_id', 'action', 'by', 'emoji', 'reaction',
        'media_id', 'like_count', 'like_delta', 'comments_count', 'comments_delta',
        'occurred_at',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
    ];
}
