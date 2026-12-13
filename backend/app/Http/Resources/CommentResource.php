<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Forma pública de un comentario (API y webhooks `comment.*`). Contractual:
 * sumar campos OK; renombrar o quitar NO.
 *
 * @mixin \App\Models\Comment
 */
class CommentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'comment',
            'channel_id' => $this->channel_id,
            'direction' => $this->direction,
            'status' => $this->status,
            'external_id' => $this->external_id,
            'parent_id' => $this->parent_id,
            'parent_external_id' => $this->parent_external_id,
            'media' => $this->media_id ? ['id' => $this->media_id, 'type' => $this->media_type] : null,
            'author' => $this->author_external_id || $this->author_username
                ? ['id' => $this->author_external_id, 'username' => $this->author_username]
                : null,
            'text' => $this->text,
            'hidden' => $this->hidden_at !== null,
            'deleted' => $this->deleted_at !== null,
            'private_reply' => $this->private_reply_status ? [
                'status' => $this->private_reply_status,
                'text' => $this->private_reply_text,
                'sent_at' => $this->private_reply_at?->toIso8601String(),
            ] : null,
            'error_code' => $this->error_code,
            'error_message' => $this->error_message,
            'commented_at' => $this->commented_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
