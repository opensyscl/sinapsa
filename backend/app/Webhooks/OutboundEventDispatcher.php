<?php

namespace App\Webhooks;

use App\Jobs\DeliverWebhookJob;
use App\Models\Comment;
use App\Models\MediaStat;
use App\Models\Mention;
use App\Models\Publication;
use App\Models\Message;
use App\Models\WaTemplate;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\Workspace;

/**
 * Punto único de salida para eventos del workspace hacia el exterior.
 *
 *   $dispatcher->messageReceived($message);
 *   $dispatcher->messageStatus('message.delivered', $message);
 *   $dispatcher->templateStatusUpdated($template);
 *
 * Lo que hace:
 *  1) Construye el payload normalizado (EventPayloadBuilder).
 *  2) Busca todos los endpoints activos del workspace suscritos al evento.
 *  3) Por cada endpoint persiste un WebhookDelivery (status='pending')
 *     y dispatcheia DeliverWebhookJob a la cola `webhooks-out`.
 *
 * Importante: NO hace HTTP en plena petición. Outbox pattern — la persistencia
 * es la fuente de verdad y el job se ocupa del transporte con retries.
 */
class OutboundEventDispatcher
{
    public function __construct(
        protected EventPayloadBuilder $builder,
    ) {}

    public function messageReceived(Message $message): void
    {
        $this->emit(
            'message.received',
            $message->workspace_id,
            fn (Workspace $w) => $this->builder->forMessage('message.received', $message, $w),
        );
    }

    public function messageSent(Message $message): void
    {
        $this->emit(
            'message.sent',
            $message->workspace_id,
            fn (Workspace $w) => $this->builder->forMessage('message.sent', $message, $w),
        );
    }

    /** `comment.received`, `comment.sent`, `comment.hidden`, `comment.unhidden`, `comment.deleted`, `comment.failed` */
    public function commentEvent(string $eventType, Comment $comment, string $action): void
    {
        $this->emit(
            $eventType,
            $comment->workspace_id,
            fn (Workspace $w) => $this->builder->forComment($eventType, $comment, $w, $action),
        );
    }

    /** `message.reaction`: alguien reaccionó a un mensaje o quitó su reacción. */
    public function messageReaction(Message $message, array $reaction): void
    {
        $this->emit(
            'message.reaction',
            $message->workspace_id,
            fn (Workspace $w) => $this->builder->forReaction($message, $w, $reaction),
        );
    }

    /** `mention.received`: etiquetaron a la cuenta en una publicación, comentario o historia. */
    public function mentionReceived(Mention $mention): void
    {
        $this->emit(
            'mention.received',
            $mention->workspace_id,
            fn (Workspace $w) => $this->builder->forMention($mention, $w),
        );
    }

    /** `media.published` o `media.publish_failed`: terminó una publicación pedida por API. */
    public function publicationEvent(string $eventType, Publication $publication): void
    {
        $this->emit(
            $eventType,
            $publication->workspace_id,
            fn (Workspace $w) => $this->builder->forPublication($eventType, $publication, $w),
        );
    }

    /** `media.reactions_updated`: cambiaron los me gusta o comentarios de una publicación. */
    public function mediaReactions(MediaStat $stat, array $previous): void
    {
        $this->emit(
            'media.reactions_updated',
            $stat->workspace_id,
            fn (Workspace $w) => $this->builder->forMediaReactions($stat, $previous, $w),
        );
    }

    public function messageStatus(string $eventType, Message $message): void
    {
        $this->emit(
            $eventType,
            $message->workspace_id,
            fn (Workspace $w) => $this->builder->forMessage($eventType, $message, $w),
        );
    }

    public function templateStatusUpdated(WaTemplate $template): void
    {
        $this->emit(
            'template.status_updated',
            $template->workspace_id,
            fn (Workspace $w) => $this->builder->forTemplate('template.status_updated', $template, $w),
        );
    }

    /**
     * Helper genérico: localiza endpoints suscritos y crea deliveries.
     *
     * @param  callable(Workspace): array  $buildPayload  closure que construye el payload (lazy).
     */
    protected function emit(string $eventType, int $workspaceId, callable $buildPayload): void
    {
        $workspace = Workspace::find($workspaceId);
        if (! $workspace) {
            return;
        }

        $endpoints = WebhookEndpoint::withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', [WebhookEndpoint::STATUS_ACTIVE, WebhookEndpoint::STATUS_FAILING])
            ->get()
            ->filter(fn (WebhookEndpoint $e) => $e->isSubscribedTo($eventType));

        if ($endpoints->isEmpty()) {
            return; // sin subscribers, nada que entregar
        }

        $payload = $buildPayload($workspace);

        foreach ($endpoints as $endpoint) {
            $delivery = WebhookDelivery::create([
                'workspace_id' => $workspace->id,
                'endpoint_id' => $endpoint->id,
                'event_id' => $payload['id'],
                'event_type' => $eventType,
                'payload' => $payload,
                'attempt' => 0,
                'status' => WebhookDelivery::STATUS_PENDING,
            ]);

            DeliverWebhookJob::dispatch($delivery->id)
                ->onQueue(config('sinapsa.queues.webhooks_out'));
        }
    }
}
