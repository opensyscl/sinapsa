<?php

namespace App\Webhooks;

use App\Http\Resources\CommentResource;
use App\Http\Resources\ContactMiniResource;
use App\Http\Resources\MessageResource;
use App\Http\Resources\WaTemplateResource;
use App\Models\Channel;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\MediaStat;
use App\Models\Mention;
use App\Models\Publication;
use App\Models\Message;
use App\Models\WaTemplate;
use App\Models\Workspace;
use Illuminate\Support\Str;

/**
 * Construye el payload normalizado que enviamos al cliente externo.
 *
 * Forma canónica (Stripe-like):
 *   {
 *     "id":          "evt_01HK...",
 *     "type":        "message.received",
 *     "workspace_id": 1,
 *     "occurred_at": "2026-04-28T10:21:43Z",
 *     "data": { ... }
 *   }
 *
 * Importante: este payload es contractual con los integradores. Cualquier
 * cambio estructural ROMPE clientes. Sumar campos OK; renombrar/quitar NO.
 */
class EventPayloadBuilder
{
    /**
     * Genera un identificador único para el evento (`evt_<ULID>`).
     */
    public static function newEventId(): string
    {
        return 'evt_' . Str::ulid();
    }

    /**
     * Payload para `comment.*`. `action` dice qué se hizo: received, reply,
     * private_reply, hide, unhide o delete. En `comment.sent` de una respuesta
     * pública, `comment` es la respuesta y `parent` el comentario respondido.
     */
    public function forComment(string $eventType, Comment $comment, Workspace $workspace, string $action): array
    {
        $comment->loadMissing(['channel', 'parent']);

        return [
            'id' => self::newEventId(),
            'type' => $eventType,
            'workspace_id' => $workspace->id,
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'action' => $action,
                'channel' => $this->channel($comment->channel),
                'comment' => (new CommentResource($comment))->toArray(request()),
                'parent' => $comment->parent ? (new CommentResource($comment->parent))->toArray(request()) : null,
            ],
        ];
    }

    /**
     * Payload para `message.received` / `message.sent` / `message.failed` —
     * cualquier evento centrado en un Message.
     */
    public function forMessage(string $eventType, Message $message, Workspace $workspace): array
    {
        $message->loadMissing(['conversation', 'channel', 'contact']);

        return [
            'id' => self::newEventId(),
            'type' => $eventType,
            'workspace_id' => $workspace->id,
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'channel' => $this->channel($message->channel),
                'contact' => $message->contact
                    ? (new ContactMiniResource($message->contact))->toArray(request())
                    : null,
                'conversation' => $this->conversation($message->conversation),
                'message' => (new MessageResource($message))->toArray(request()),
            ],
        ];
    }

    /**
     * `message.reaction`: mismo shape que forMessage más `data.reaction`
     * { action: react|unreact, by: contact|account, emoji, reaction }.
     */
    public function forReaction(Message $message, Workspace $workspace, array $reaction): array
    {
        $payload = $this->forMessage('message.reaction', $message, $workspace);
        $payload['data']['reaction'] = $reaction;

        return $payload;
    }

    /** Payload para `mention.received`. */
    public function forMention(Mention $mention, Workspace $workspace): array
    {
        $mention->loadMissing('channel');

        return [
            'id' => self::newEventId(),
            'type' => 'mention.received',
            'workspace_id' => $workspace->id,
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'channel' => $this->channel($mention->channel),
                'mention' => $mention->toPublicArray(),
            ],
        ];
    }

    /** Payload para `media.published` y `media.publish_failed`. */
    public function forPublication(string $eventType, Publication $publication, Workspace $workspace): array
    {
        $publication->loadMissing('channel');

        return [
            'id' => self::newEventId(),
            'type' => $eventType,
            'workspace_id' => $workspace->id,
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'channel' => $this->channel($publication->channel),
                'publication' => $publication->toPublicArray(),
            ],
        ];
    }

    /**
     * Payload para `media.reactions_updated`: cambiaron los me gusta o comentarios de una
     * publicación. Sale de la revisión cada 10 min (Instagram no avisa los me gusta ni dice
     * quién fue). `delta` es null si Instagram no devolvió el número esta vez o la anterior.
     */
    public function forMediaReactions(MediaStat $stat, array $previous, Workspace $workspace): array
    {
        $stat->loadMissing('channel');
        $count = fn (?int $now, ?int $before) => [
            'count' => $now,
            'previous' => $before,
            'delta' => $now !== null && $before !== null ? $now - $before : null,
        ];

        return [
            'id' => self::newEventId(),
            'type' => 'media.reactions_updated',
            'workspace_id' => $workspace->id,
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'channel' => $this->channel($stat->channel),
                'media' => [
                    'id' => $stat->media_id,
                    'product_type' => $stat->product_type,
                    'caption' => $stat->caption,
                    'permalink' => $stat->permalink,
                    'thumbnail_url' => $stat->thumbnail_url,
                    'published_at' => $stat->published_at?->toIso8601String(),
                ],
                'likes' => $count($stat->like_count, $previous['like_count'] ?? null),
                'comments' => $count($stat->comments_count, $previous['comments_count'] ?? null),
                'checked_at' => $stat->checked_at->toIso8601String(),
            ],
        ];
    }

    /**
     * Payload para `message.delivered` / `message.read` — mismo shape que
     * forMessage pero conceptualmente un status update.
     */
    public function forMessageStatus(string $eventType, Message $message, Workspace $workspace): array
    {
        return $this->forMessage($eventType, $message, $workspace);
    }

    public function forTemplate(string $eventType, WaTemplate $template, Workspace $workspace): array
    {
        $template->loadMissing('channel');

        return [
            'id' => self::newEventId(),
            'type' => $eventType,
            'workspace_id' => $workspace->id,
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'channel' => $template->channel ? [
                    'id' => $template->channel->id,
                    'type' => $template->channel->type,
                    'display_name' => $template->channel->display_name,
                ] : null,
                'template' => (new WaTemplateResource($template))->toArray(request()),
            ],
        ];
    }

    private function channel(?Channel $channel): ?array
    {
        if (! $channel) {
            return null;
        }

        return [
            'id' => $channel->id,
            'type' => $channel->type,
            'display_name' => $channel->display_name,
        ];
    }

    private function conversation(?Conversation $conversation): ?array
    {
        if (! $conversation) {
            return null;
        }

        return [
            'id' => $conversation->id,
            'external_thread_id' => $conversation->external_thread_id,
            'status' => $conversation->status,
        ];
    }
}
