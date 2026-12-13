<?php

namespace App\Http\Controllers\Api\V1;

use App\Channels\Instagram\Services\InstagramBusinessLoginService;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\CommentResource;
use App\Jobs\PerformCommentAction;
use App\Models\Comment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Comentarios de Instagram por API pública.
 *
 *   GET    /api/v1/comments                       lista (channel_id, media_id, status, direction; cursor)
 *   GET    /api/v1/comments/{id}
 *   POST   /api/v1/comments/{id}/reply            { text }  respuesta pública, 202 en cola
 *   POST   /api/v1/comments/{id}/private-reply    { text }  mensaje directo a quien comentó, 202
 *   POST   /api/v1/comments/{id}/hide             { hidden: bool }  202
 *   DELETE /api/v1/comments/{id}                  202
 *
 * El resultado real llega por webhook: comment.sent, comment.hidden, comment.unhidden,
 * comment.deleted o comment.failed.
 */
class PublicCommentController extends Controller
{
    /** Límites de Instagram */
    public const REPLY_MAX = 2200;
    public const PRIVATE_REPLY_MAX = 1000;

    public function index(Request $request): JsonResponse
    {
        $q = Comment::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $request->user()->workspace_id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($channelId = $request->integer('channel_id')) {
            $q->where('channel_id', $channelId);
        }
        if ($mediaId = $request->string('media_id')->toString()) {
            $q->where('media_id', $mediaId);
        }
        if ($status = $request->string('status')->toString()) {
            $q->where('status', $status);
        }
        if ($direction = $request->string('direction')->toString()) {
            $q->where('direction', $direction);
        }

        $limit = max(1, min((int) $request->integer('limit', 50), 200));
        $comments = $q->cursorPaginate($limit);

        return response()->json([
            'data' => CommentResource::collection($comments->items())->resolve($request),
            'meta' => [
                'next_cursor' => $comments->nextCursor()?->encode(),
                'prev_cursor' => $comments->previousCursor()?->encode(),
            ],
        ]);
    }

    public function show(Request $request, string $comment): JsonResponse
    {
        return response()->json((new CommentResource($this->find($request, $comment)))->resolve($request));
    }

    public function reply(Request $request, string $comment): JsonResponse
    {
        $target = $this->actionable($request, $comment);
        $text = $this->text($request, self::REPLY_MAX);

        // Instagram tiene un solo nivel de respuestas: si respondes a una respuesta, va al comentario de arriba
        $root = $target;
        if ($target->parent_external_id) {
            $root = Comment::withoutGlobalScopes()
                ->where('channel_id', $target->channel_id)
                ->where('external_id', $target->parent_external_id)
                ->first() ?? $target;
        } elseif ($target->direction === Comment::DIRECTION_OUTBOUND && $target->parent) {
            $root = $target->parent;
        }
        if (! $root->external_id) {
            throw ApiException::invalidRequest('comment_not_sent', 'This comment has not been published yet.');
        }

        $reply = Comment::create([
            'workspace_id' => $target->workspace_id,
            'channel_id' => $target->channel_id,
            'parent_id' => $root->id,
            'direction' => Comment::DIRECTION_OUTBOUND,
            'parent_external_id' => $root->external_id,
            'media_id' => $root->media_id,
            'media_type' => $root->media_type,
            'author_external_id' => $target->channel->external_id,
            'author_username' => $target->channel->config['username'] ?? null,
            'text' => $text,
            'status' => Comment::STATUS_QUEUED,
        ]);

        PerformCommentAction::dispatch($reply->id, 'reply')->onQueue('outbound');

        return response()->json((new CommentResource($reply))->resolve($request), 202);
    }

    public function privateReply(Request $request, string $comment): JsonResponse
    {
        $target = $this->actionable($request, $comment);
        $text = $this->text($request, self::PRIVATE_REPLY_MAX);

        if ($target->direction !== Comment::DIRECTION_INBOUND) {
            throw ApiException::invalidRequest('comment_not_inbound', 'You can only reply privately to comments from other people.');
        }
        if (in_array($target->private_reply_status, [Comment::STATUS_QUEUED, Comment::STATUS_SENT], true)) {
            throw new ApiException(ApiException::TYPE_INVALID_REQUEST, 'private_reply_already_sent', 'Instagram allows one private reply per comment.', status: 409);
        }
        if (! $target->privateReplyWindowOpen()) {
            throw ApiException::invalidRequest('private_reply_window_expired', 'Private replies are only allowed within 7 days of the comment.');
        }

        $target->forceFill([
            'private_reply_status' => Comment::STATUS_QUEUED,
            'private_reply_text' => $text,
            'error_code' => null,
            'error_message' => null,
        ])->save();

        PerformCommentAction::dispatch($target->id, 'private_reply', $text)->onQueue('outbound');

        return response()->json((new CommentResource($target))->resolve($request), 202);
    }

    public function hide(Request $request, string $comment): JsonResponse
    {
        $target = $this->actionable($request, $comment);
        $data = $request->validate(['hidden' => ['required', 'boolean']]);

        if ($target->direction !== Comment::DIRECTION_INBOUND) {
            throw ApiException::invalidRequest('comment_not_inbound', 'Instagram only lets you hide comments from other people.');
        }

        PerformCommentAction::dispatch($target->id, $data['hidden'] ? 'hide' : 'unhide')->onQueue('outbound');

        return response()->json((new CommentResource($target))->resolve($request), 202);
    }

    public function destroy(Request $request, string $comment): JsonResponse
    {
        $target = $this->actionable($request, $comment);
        if (! $target->external_id) {
            throw ApiException::invalidRequest('comment_not_sent', 'This comment has not been published yet.');
        }

        PerformCommentAction::dispatch($target->id, 'delete')->onQueue('outbound');

        return response()->json((new CommentResource($target))->resolve($request), 202);
    }

    // ─────────────────────────────────────────────────────────────

    protected function find(Request $request, string $id): Comment
    {
        $comment = ctype_digit($id)
            ? Comment::withoutGlobalScopes()->with(['channel', 'parent'])->find((int) $id)
            : null;

        if (! $comment || $comment->workspace_id !== $request->user()->workspace_id) {
            throw ApiException::permission('not_found', 'Comment not found in this workspace.');
        }

        return $comment;
    }

    /** Comentario sobre el que se puede actuar: existe, no está borrado y su canal puede manejar comentarios. */
    protected function actionable(Request $request, string $id): Comment
    {
        $comment = $this->find($request, $id);

        if ($comment->isDeleted()) {
            throw ApiException::invalidRequest('comment_deleted', 'This comment was deleted.');
        }
        if (! $comment->channel || ! $comment->channel->isConnected()) {
            throw ApiException::invalidRequest('channel_not_connected', 'The channel is not connected. Ask the user to reconnect it.');
        }
        if (! InstagramBusinessLoginService::channelHasComments($comment->channel)) {
            throw ApiException::permission('comments_not_enabled', 'This Instagram account did not grant comment permissions. Ask the user to reconnect it.');
        }

        return $comment;
    }

    protected function text(Request $request, int $max): string
    {
        $text = trim((string) $request->input('text'));
        if ($text === '') {
            throw ApiException::invalidRequest('missing_text', 'text is required.', 'text');
        }
        if (mb_strlen($text) > $max) {
            throw ApiException::invalidRequest('text_too_long', "text must be at most {$max} characters.", 'text');
        }

        return $text;
    }
}
