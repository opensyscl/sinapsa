<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Mention;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Menciones de Instagram por API pública.
 *
 *   GET /api/v1/mentions   (channel_id, kind=caption|comment|story, limit; cursor)
 *
 * Cada mención nueva también se avisa por webhook con `mention.received`.
 */
class PublicMentionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'kind' => ['nullable', Rule::in([Mention::KIND_CAPTION, Mention::KIND_COMMENT, Mention::KIND_STORY])],
            'channel_id' => ['nullable', 'integer'],
            'limit' => ['nullable', 'integer'],
        ]);

        $q = Mention::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $request->user()->workspace_id)
            ->orderByDesc('mentioned_at')
            ->orderByDesc('id');

        if ($channelId = $request->integer('channel_id')) {
            $q->where('channel_id', $channelId);
        }
        if ($kind = $request->string('kind')->toString()) {
            $q->where('kind', $kind);
        }

        $limit = max(1, min((int) $request->integer('limit', 50), 200));
        $page = $q->cursorPaginate($limit);

        return response()->json([
            'data' => collect($page->items())->map(fn (Mention $m) => $m->toPublicArray())->all(),
            'meta' => [
                'next_cursor' => $page->nextCursor()?->encode(),
                'prev_cursor' => $page->previousCursor()?->encode(),
            ],
        ]);
    }
}
