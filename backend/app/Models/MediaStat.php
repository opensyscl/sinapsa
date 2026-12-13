<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Última foto de me gusta y comentarios de una publicación de Instagram. */
class MediaStat extends Model
{
    use BelongsToWorkspace;

    protected $fillable = [
        'workspace_id', 'channel_id', 'media_id', 'product_type', 'caption', 'permalink', 'thumbnail_url',
        'like_count', 'comments_count', 'published_at', 'checked_at',
    ];

    protected $casts = [
        'published_at' => 'datetime',
        'checked_at' => 'datetime',
    ];

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }
}
