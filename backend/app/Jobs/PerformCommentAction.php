<?php

namespace App\Jobs;

use App\Channels\ChannelAdapterRegistry;
use App\Channels\DTO\SendResult;
use App\Channels\Instagram\InstagramAdapter;
use App\Models\Comment;
use App\Webhooks\OutboundEventDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Ejecuta en Instagram una acción sobre un comentario y avisa el resultado por webhook.
 *
 *  - reply:         `$commentId` es la RESPUESTA nuestra (outbound, en cola); se publica bajo su parent.
 *  - private_reply: mensaje directo a quien escribió `$commentId`.
 *  - hide / unhide / delete: sobre `$commentId`.
 *
 * Éxito → comment.sent (reply, private_reply), comment.hidden, comment.unhidden o comment.deleted.
 * Fallo → comment.failed con `action`, error_code y error_message.
 */
class PerformCommentAction implements ShouldQueue
{
    use Queueable;

    public const ACTIONS = ['reply', 'private_reply', 'hide', 'unhide', 'delete'];

    public int $tries = 4;
    public array $backoff = [10, 30, 120, 600];

    public function __construct(
        public int $commentId,
        public string $action,
        public ?string $text = null,
    ) {}

    public function handle(ChannelAdapterRegistry $adapters): void
    {
        $comment = Comment::withoutGlobalScopes()->with(['channel', 'parent'])->find($this->commentId);
        if (! $comment) {
            return;
        }

        $channel = $comment->channel;
        if (! $channel || ! $channel->isConnected()) {
            $this->fail($comment, 'channel_not_connected', 'El canal no está conectado.');

            return;
        }

        /** @var InstagramAdapter $adapter */
        $adapter = $adapters->for($channel->type);

        $result = match ($this->action) {
            'reply' => $adapter->replyToComment($channel, (string) $comment->parent?->external_id, (string) $comment->text),
            'private_reply' => $adapter->privateReplyToComment($channel, (string) $comment->external_id, (string) $this->text),
            'hide' => $adapter->setCommentHidden($channel, (string) $comment->external_id, true),
            'unhide' => $adapter->setCommentHidden($channel, (string) $comment->external_id, false),
            'delete' => $adapter->deleteComment($channel, (string) $comment->external_id),
        };

        if ($result->success) {
            $this->succeed($comment, $result);

            return;
        }

        Log::warning('comment.action_failed', [
            'comment_id' => $comment->id,
            'action' => $this->action,
            'error_code' => $result->error_code,
            'error_message' => $result->error_message,
        ]);

        if ($this->isPermanentError($result->error_code)) {
            $this->fail($comment, (string) $result->error_code, $result->error_message);

            return;
        }

        throw new RuntimeException("Instagram comment {$this->action} failed [{$result->error_code}]: {$result->error_message}");
    }

    /** Se agotaron los reintentos. */
    public function failed(?Throwable $e): void
    {
        $comment = Comment::withoutGlobalScopes()->find($this->commentId);
        if ($comment) {
            $this->fail($comment, 'send_failed', $e?->getMessage() ?? 'Instagram no respondió.');
        }
    }

    protected function succeed(Comment $comment, SendResult $result): void
    {
        $event = match ($this->action) {
            'reply', 'private_reply' => 'comment.sent',
            'hide' => 'comment.hidden',
            'unhide' => 'comment.unhidden',
            'delete' => 'comment.deleted',
        };

        $comment->forceFill(match ($this->action) {
            'reply' => ['status' => Comment::STATUS_SENT, 'external_id' => $result->external_id, 'commented_at' => now(), 'error_code' => null, 'error_message' => null],
            'private_reply' => ['private_reply_status' => Comment::STATUS_SENT, 'private_reply_message_id' => $result->external_id, 'private_reply_at' => now()],
            'hide' => ['hidden_at' => now()],
            'unhide' => ['hidden_at' => null],
            'delete' => ['deleted_at' => now()],
        })->save();

        app(OutboundEventDispatcher::class)->commentEvent($event, $comment, $this->action);
    }

    protected function fail(Comment $comment, string $code, ?string $error): void
    {
        $comment->forceFill(match ($this->action) {
            'reply' => ['status' => Comment::STATUS_FAILED, 'error_code' => $code, 'error_message' => $error],
            // El comentario original no falló: solo la respuesta privada
            'private_reply' => ['private_reply_status' => Comment::STATUS_FAILED, 'error_code' => $code, 'error_message' => $error],
            default => ['error_code' => $code, 'error_message' => $error],
        })->save();

        app(OutboundEventDispatcher::class)->commentEvent('comment.failed', $comment, $this->action);
    }

    /**
     * Errores donde reintentar no sirve: parámetro inválido (100), sin permiso (10, 200),
     * token inválido (190) o un 4xx HTTP sin código de Meta. Los límites de uso
     * (4, 17, 32, 613) y los 5xx sí se reintentan.
     */
    protected function isPermanentError(?string $code): bool
    {
        if (! $code) {
            return false;
        }
        $base = explode('/', $code)[0];

        return in_array($base, ['channel_no_token', '100', '10', '190', '200'], true)
            || (preg_match('/^4\d\d$/', $base) === 1 && $base !== '429');
    }
}
