<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MediaStat;
use App\Models\Message;
use App\Models\ReactionEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Historial de reacciones por API pública.
 *
 *   GET /api/v1/reactions   (channel_id, kind=message|media, limit; cursor)
 *
 * kind=message: alguien reaccionó a un mensaje directo (o quitó la reacción). Llega al instante.
 * kind=media: cambiaron los me gusta o comentarios de una publicación. Sale de la revisión
 * cada 10 min; Instagram no dice quién dio me gusta, solo el total.
 */
class PublicReactionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'kind' => ['nullable', Rule::in([ReactionEvent::KIND_MESSAGE, ReactionEvent::KIND_MEDIA])],
            'channel_id' => ['nullable', 'integer'],
            'limit' => ['nullable', 'integer'],
        ]);

        $workspaceId = $request->user()->workspace_id;
        $q = ReactionEvent::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');

        if ($channelId = $request->integer('channel_id')) {
            $q->where('channel_id', $channelId);
        }
        if ($kind = $request->string('kind')->toString()) {
            $q->where('kind', $kind);
        }

        $limit = max(1, min((int) $request->integer('limit', 50), 200));
        $page = $q->cursorPaginate($limit);
        $items = collect($page->items());

        // messages está particionada: se cargan aparte en una sola consulta
        $messages = Message::withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->whereIn('id', $items->pluck('message_id')->filter()->unique())
            ->with('contact')
            ->get()
            ->keyBy('id');
        $media = MediaStat::withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->whereIn('media_id', $items->pluck('media_id')->filter()->unique())
            ->get()
            ->keyBy(fn (MediaStat $m) => "{$m->channel_id}:{$m->media_id}");

        return response()->json([
            'data' => $items->map(fn (ReactionEvent $e) => $this->shape($e, $messages, $media))->all(),
            'meta' => [
                'next_cursor' => $page->nextCursor()?->encode(),
                'prev_cursor' => $page->previousCursor()?->encode(),
            ],
        ]);
    }

    protected function shape(ReactionEvent $e, $messages, $media): array
    {
        $base = [
            'id' => $e->id,
            'object' => 'reaction',
            'kind' => $e->kind,
            'channel_id' => $e->channel_id,
            'occurred_at' => $e->occurred_at->toIso8601String(),
        ];

        if ($e->kind === ReactionEvent::KIND_MESSAGE) {
            $m = $messages->get($e->message_id);

            return $base + [
                'action' => $e->action,
                'by' => $e->by,
                'emoji' => $e->emoji,
                'reaction' => $e->reaction,
                'message' => $m ? [
                    'id' => $m->id,
                    'conversation_id' => $m->conversation_id,
                    'direction' => $m->direction,
                    'type' => $m->type,
                    'text' => $m->body,
                ] : null,
                'contact' => $m?->contact ? [
                    'id' => $m->contact->id,
                    'name' => $m->contact->name,
                    'avatar_url' => $m->contact->avatar_url,
                ] : null,
            ];
        }

        $stat = $media->get("{$e->channel_id}:{$e->media_id}");

        return $base + [
            'media' => [
                'id' => $e->media_id,
                'product_type' => $stat?->product_type,
                'caption' => $stat?->caption,
                'permalink' => $stat?->permalink,
                'thumbnail_url' => $stat?->thumbnail_url,
            ],
            'likes' => ['count' => $e->like_count, 'delta' => $e->like_delta],
            'comments' => ['count' => $e->comments_count, 'delta' => $e->comments_delta],
        ];
    }
}
