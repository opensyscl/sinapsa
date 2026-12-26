<?php

namespace App\Jobs;

use App\Channels\ChannelAdapterRegistry;
use App\Channels\DTO\NormalizedComment;
use App\Channels\DTO\NormalizedContact;
use App\Channels\DTO\NormalizedMention;
use App\Channels\DTO\NormalizedMessage;
use App\Channels\DTO\NormalizedReaction;
use App\Channels\DTO\NormalizedStatus;
use App\Channels\DTO\NormalizedTemplateUpdate;
use App\Channels\Enums\MessageDirection;
use App\Events\MessageReceived;
use App\Events\MessageStatusUpdated;
use App\Models\Channel;
use App\Models\Comment;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Mention;
use App\Models\Message;
use App\Models\ReactionEvent;
use App\Models\UsageMeter;
use App\Models\WaTemplate;
use App\Models\WebhookInboundLog;
use App\Webhooks\OutboundEventDispatcher;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable as QueueableTrait;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Procesa un webhook entrante de Meta ya verificado y persistido en
 * `webhook_inbound_log`. Hace:
 *  1. Carga el log + canal.
 *  2. Llama al adapter para parsear → InboundParseResult.
 *  3. Por cada mensaje: upsert contact + conversation + message.
 *  4. Por cada status: actualiza status del Message correspondiente.
 *  5. Marca log.processed_at.
 *
 * Idempotencia: external_id de Meta (wamid) es único por mensaje. Si ya existe,
 * skip insert. Esto cubre el caso de Meta reenviando el mismo payload tras un 5xx.
 */
class ProcessIncomingMetaWebhook implements ShouldQueue
{
    use Queueable, QueueableTrait;

    public int $tries = 5;

    public int $backoff = 30; // segundos, exponencial: 30, 60, 120, 240, 480

    public function __construct(
        public int $logId,
        public int $channelId,
        public string $channelType,
    ) {}

    public function handle(ChannelAdapterRegistry $adapters): void
    {
        $log = WebhookInboundLog::find($this->logId);
        if (! $log) {
            return;
        }

        $channel = Channel::withoutGlobalScopes()->find($this->channelId);
        if (! $channel) {
            $log->update(['processing_error' => 'Channel not found']);

            return;
        }

        try {
            $adapter = $adapters->for($this->channelType);
            $result = $adapter->parseInbound($log->payload);

            // Fuera de la transacción: baja los archivos que WhatsApp manda solo por id (HTTP)
            $this->downloadedMedia = $this->downloadInboundMedia($channel, $adapter, $result->messages);
            // Fuera de la transacción: el nombre y la foto que Instagram y Messenger no mandan (HTTP)
            $this->profiles = $this->fetchContactProfiles($channel, $adapter, $result->messages);

            DB::transaction(function () use ($result, $channel) {
                foreach ($result->messages as $msg) {
                    $this->ingestInboundMessage($channel, $msg);
                }
                foreach ($result->statuses as $status) {
                    $this->ingestStatus($channel, $status);
                }
                foreach ($result->template_updates as $update) {
                    $this->ingestTemplateUpdate($channel, $update);
                }
                foreach ($result->comments as $comment) {
                    $this->ingestComment($channel, $comment);
                }
                foreach ($result->reactions as $reaction) {
                    $this->ingestReaction($channel, $reaction);
                }
            });

            // Fuera de la transacción: pide a Instagram el texto y el autor (HTTP)
            foreach ($result->mentions as $mention) {
                $this->ingestMention($channel, $mention, $adapter);
            }

            $log->update(['processed_at' => now()]);
        } catch (Throwable $e) {
            Log::error('meta.webhook.process_failed', [
                'log_id' => $log->id,
                'error' => $e->getMessage(),
            ]);
            $log->update(['processing_error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Comentario nuevo en una publicación. Idempotente por (canal, id de Instagram):
     * si Meta lo reenvía, no se duplica ni se vuelve a avisar.
     */
    protected function ingestComment(Channel $channel, NormalizedComment $c): void
    {
        $exists = Comment::withoutGlobalScopes()
            ->where('channel_id', $channel->id)
            ->where('external_id', $c->external_id)
            ->exists();
        if ($exists) {
            return;
        }

        $parent = $c->parent_external_id
            ? Comment::withoutGlobalScopes()->where('channel_id', $channel->id)->where('external_id', $c->parent_external_id)->first()
            : null;

        $comment = Comment::withoutGlobalScopes()->create([
            'workspace_id' => $channel->workspace_id,
            'channel_id' => $channel->id,
            'parent_id' => $parent?->id,
            'direction' => Comment::DIRECTION_INBOUND,
            'external_id' => $c->external_id,
            'parent_external_id' => $c->parent_external_id,
            'media_id' => $c->media_id,
            'media_type' => $c->media_type,
            'author_external_id' => $c->author_external_id,
            'author_username' => $c->author_username,
            'text' => $c->text,
            'status' => Comment::STATUS_RECEIVED,
            'commented_at' => Carbon::parse($c->timestamp),
            'raw_payload' => $c->raw,
        ]);

        app(OutboundEventDispatcher::class)->commentEvent('comment.received', $comment, 'received');
    }

    /**
     * Mención en una publicación o comentario ajeno. Idempotente por (canal, media, comentario).
     * Si Instagram no deja leer el texto o el autor, se guarda y se avisa igual, con null.
     */
    protected function ingestMention(Channel $channel, NormalizedMention $m, $adapter): void
    {
        $kind = $m->comment_id ? Mention::KIND_COMMENT : Mention::KIND_CAPTION;
        $key = "{$kind}:{$m->media_id}:".($m->comment_id ?? '');
        if (Mention::withoutGlobalScopes()->where('channel_id', $channel->id)->where('dedupe_key', $key)->exists()) {
            return;
        }

        $details = method_exists($adapter, 'mentionDetails')
            ? $adapter->mentionDetails($channel, $m->media_id, $m->comment_id)
            : [];

        $mention = Mention::withoutGlobalScopes()->firstOrCreate(
            ['channel_id' => $channel->id, 'dedupe_key' => $key],
            [
                'workspace_id' => $channel->workspace_id,
                'kind' => $kind,
                'media_id' => $m->media_id,
                'comment_id' => $m->comment_id,
                'mentioned_at' => Carbon::parse($m->timestamp),
                'raw_payload' => $m->raw,
            ] + array_filter($details, fn ($v) => $v !== null),
        );

        if ($mention->wasRecentlyCreated) {
            app(OutboundEventDispatcher::class)->mentionReceived($mention);
        }
    }

    /**
     * Mención en una historia: Instagram la manda como mensaje directo con un adjunto
     * `story_mention`. El mensaje sigue llegando como message.received; además se guarda
     * la mención y se avisa con mention.received.
     */
    protected function ingestStoryMention(Channel $channel, Message $message, Contact $contact, NormalizedMessage $msg): void
    {
        $attachment = collect((array) data_get($msg->raw, 'message.attachments', []))
            ->firstWhere('type', 'story_mention');
        if (! $attachment || ! $msg->external_id) {
            return;
        }

        $mention = Mention::withoutGlobalScopes()->firstOrCreate(
            ['channel_id' => $channel->id, 'dedupe_key' => "story:{$msg->external_id}"],
            [
                'workspace_id' => $channel->workspace_id,
                'kind' => Mention::KIND_STORY,
                'message_id' => $message->id,
                'contact_id' => $contact->id,
                'media_url' => data_get($attachment, 'payload.url'),
                'mentioned_at' => Carbon::parse($msg->timestamp),
                'raw_payload' => $attachment,
            ],
        );

        if ($mention->wasRecentlyCreated) {
            app(OutboundEventDispatcher::class)->mentionReceived($mention);
        }
    }

    /**
     * Reacción a un mensaje directo. Una por lado (contacto / cuenta): reaccionar otra vez
     * reemplaza y quitarla la borra. Si Meta repite el aviso, no cambia nada y no se avisa.
     * Si el mensaje no está en Sinapsa (anterior a conectar la cuenta), se ignora.
     */
    protected function ingestReaction(Channel $channel, NormalizedReaction $r): void
    {
        $message = Message::withoutGlobalScopes()
            ->where('workspace_id', $channel->workspace_id)
            ->where('channel_id', $channel->id)
            ->where('external_id', $r->message_external_id)
            ->first();
        if (! $message) {
            Log::info('meta.reaction.unknown_message', ['channel_id' => $channel->id, 'mid' => $r->message_external_id]);

            return;
        }

        $current = collect($message->reactions ?? []);
        $previous = $current->firstWhere('by', $r->by);
        $others = $current->reject(fn ($x) => ($x['by'] ?? null) === $r->by)->values();

        if ($r->action === 'react') {
            if ($previous && ($previous['emoji'] ?? null) === $r->emoji && ($previous['reaction'] ?? null) === $r->reaction) {
                return;
            }
            $entry = ['by' => $r->by, 'emoji' => $r->emoji, 'reaction' => $r->reaction, 'reacted_at' => $r->timestamp];
            $next = $others->push($entry)->all();
            $event = ['action' => 'react', 'by' => $r->by, 'emoji' => $r->emoji, 'reaction' => $r->reaction];
        } else {
            if (! $previous) {
                return;
            }
            $next = $others->all();
            // Al quitarla Meta no dice cuál era: va la que teníamos
            $event = ['action' => 'unreact', 'by' => $r->by, 'emoji' => $previous['emoji'] ?? null, 'reaction' => $previous['reaction'] ?? null];
        }

        $message->forceFill(['reactions' => $next ?: null])->save();
        ReactionEvent::withoutGlobalScopes()->create([
            'workspace_id' => $channel->workspace_id,
            'channel_id' => $channel->id,
            'kind' => ReactionEvent::KIND_MESSAGE,
            'message_id' => $message->id,
            'contact_id' => $message->contact_id,
            'occurred_at' => Carbon::parse($r->timestamp),
        ] + $event);
        app(OutboundEventDispatcher::class)->messageReaction($message, $event);
    }

    /** @var array<string, array{url: string, mime: ?string}> archivos bajados, por external_id del mensaje */
    protected array $downloadedMedia = [];

    /** @var array<string, array{name: ?string, avatar_url: ?string}> perfil por external_id del contacto */
    protected array $profiles = [];

    /**
     * Pide a Meta el perfil de quien escribe cuando aún no tenemos su nombre o su foto. Una vez al día por
     * contacto como máximo: si Meta no lo da (permiso, privacidad), no se insiste en cada mensaje.
     *
     * @param  array<int, NormalizedMessage>  $messages
     * @return array<string, array{name: ?string, avatar_url: ?string}>
     */
    protected function fetchContactProfiles(Channel $channel, $adapter, array $messages): array
    {
        if (! method_exists($adapter, 'contactProfile')) {
            return [];
        }
        $out = [];
        foreach ($messages as $msg) {
            $id = $msg->contact->external_id;
            if ($id === '' || isset($out[$id]) || $msg->direction !== MessageDirection::Inbound) {
                continue;
            }
            $known = $this->findContact($channel, $msg->contact);
            if ($known && $known->name && $known->avatar_url) {
                continue;
            }
            if (! Cache::add("contact-profile:{$channel->id}:{$id}", true, now()->addDay())) {
                continue;
            }
            $out[$id] = $adapter->contactProfile($channel, $id);
        }

        return $out;
    }

    /**
     * WhatsApp manda la multimedia solo con su id: se baja antes de guardar el mensaje para que
     * message.received ya traiga media.url. Si falla, el mensaje entra igual sin archivo.
     * Los mensajes que ya teníamos (webhook repetido) no se vuelven a bajar.
     *
     * @param  NormalizedMessage[]  $messages
     */
    protected function downloadInboundMedia(Channel $channel, $adapter, array $messages): array
    {
        if (! method_exists($adapter, 'downloadMedia')) {
            return [];
        }

        $out = [];
        foreach ($messages as $msg) {
            if (! $msg->external_id || ! $msg->media || $msg->media->url || ! $msg->media->external_id) {
                continue;
            }
            $known = Message::withoutGlobalScopes()
                ->where('workspace_id', $channel->workspace_id)
                ->where('external_id', $msg->external_id)
                ->exists();
            if ($known) {
                continue;
            }
            try {
                if ($file = $adapter->downloadMedia($channel, $msg->media->external_id)) {
                    $out[$msg->external_id] = $file;
                }
            } catch (Throwable $e) {
                Log::warning('meta.media.download_failed', ['message' => $msg->external_id, 'error' => $e->getMessage()]);
            }
        }

        return $out;
    }

    protected function ingestInboundMessage(Channel $channel, NormalizedMessage $msg): void
    {
        $contact = $this->upsertContact($channel, $msg->contact);
        $conversation = $this->upsertConversation($channel, $contact, $msg);

        // Idempotencia: si el wamid ya existe, salta. Postgres particionado no
        // permite UNIQUE global, así que hacemos check + insert.
        if ($msg->external_id) {
            $exists = Message::withoutGlobalScopes()
                ->where('workspace_id', $channel->workspace_id)
                ->where('external_id', $msg->external_id)
                ->exists();
            if ($exists) {
                return;
            }
        }

        // created_at lo asigna Eloquent automáticamente a now() — la marca temporal de
        // Meta vive en raw_payload (campo `timestamp`). Si la metiéramos en created_at
        // un mensaje con fecha antigua intentaría caer en una partición inexistente.
        $message = Message::create([
            'workspace_id' => $channel->workspace_id,
            'conversation_id' => $conversation->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'direction' => MessageDirection::Inbound->value,
            'status' => Message::STATUS_DELIVERED, // Inbound llegó a nosotros = entregado
            'type' => $msg->type->value,
            'external_id' => $msg->external_id,
            'body' => $msg->body,
            'media_url' => $msg->media?->url ?? ($this->downloadedMedia[$msg->external_id]['url'] ?? null),
            'media_mime' => $msg->media?->mime_type ?? ($this->downloadedMedia[$msg->external_id]['mime'] ?? null),
            'media_filename' => $msg->media?->filename,
            'quick_reply_payload' => $msg->quick_reply_payload,
            'location' => $msg->location,
            'raw_payload' => $msg->raw,
        ]);

        $conversation->forceFill([
            'last_message_at' => Carbon::parse($msg->timestamp),
            'unread_count' => $conversation->unread_count + 1,
            'metadata' => array_merge($conversation->metadata ?? [], [
                'last_inbound_at' => $msg->timestamp,
            ]),
        ])->save();

        // Realtime interno (Reverb) — refresca la bandeja sin reload
        MessageReceived::dispatch($message);

        // Outbound webhooks → notifica a CRMs/integradores externos suscritos
        app(OutboundEventDispatcher::class)->messageReceived($message);
        $this->ingestStoryMention($channel, $message, $contact, $msg);

        // Métrica de uso (no bloquea, solo cuenta)
        UsageMeter::bump($channel->workspace_id, UsageMeter::KIND_INBOUND, $channel->type);
    }

    /** Orden de los estados: solo se avanza. failed se aplica siempre. */
    protected const STATUS_LEVEL = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    /**
     * Estado de un mensaje saliente (WhatsApp: statuses[]).
     *
     *  - Solo avanza: sent → delivered → read. Meta puede mandarlos desordenados o
     *    repetidos; un estado igual o anterior al actual se ignora y no se vuelve a avisar.
     *  - read sin delivered previo marca también delivered_at.
     *  - failed se aplica siempre, con el código y el motivo de Meta (statuses[].errors[]).
     *    Si después llega sent/delivered/read (reintento que salió), se limpia el error.
     *  - Estado de un mensaje que no salió por Sinapsa (o que aún no guardó su wamid): se ignora.
     */
    protected function ingestStatus(Channel $channel, NormalizedStatus $status): void
    {
        $message = Message::withoutGlobalScopes()
            ->where('workspace_id', $channel->workspace_id)
            ->where('channel_id', $channel->id)
            ->where('external_id', $status->external_id)
            ->first();

        if (! $message) {
            Log::info('meta.status.unknown_external_id', [
                'external_id' => $status->external_id,
                'status' => $status->status,
            ]);

            return;
        }

        $new = $status->status;
        $at = Carbon::parse($status->timestamp);

        if ($new === 'failed') {
            if ($message->status === 'failed' && $message->error_code === $status->error_code) {
                return;
            }
            $update = [
                'status' => 'failed',
                'failed_at' => $at,
                'error_code' => $status->error_code ?: 'send_failed',
                'error_message' => $status->error_message,
            ];
        } else {
            $level = self::STATUS_LEVEL[$new] ?? null;
            if ($level === null) {
                return;
            }
            $current = $message->status === 'failed' ? -1 : (self::STATUS_LEVEL[$message->status] ?? 0);
            if ($level <= $current) {
                return;
            }
            $update = ['status' => $new, "{$new}_at" => $at];
            if ($new === 'read' && ! $message->delivered_at) {
                $update['delivered_at'] = $at;
            }
            if (! $message->sent_at) {
                $update['sent_at'] = $at;
            }
            if ($message->status === 'failed') {
                $update += ['error_code' => null, 'error_message' => null, 'failed_at' => null];
            }
        }

        $message->forceFill($update)->save();

        // Realtime interno: el frontend actualiza el badge de status del bubble outbound
        MessageStatusUpdated::dispatch($message);

        app(OutboundEventDispatcher::class)->messageStatus("message.{$new}", $message);
    }

    /**
     * Procesa un cambio de status de plantilla notificado por Meta. Si la plantilla
     * no existe localmente (e.g. fue creada por otro lado en Business Manager),
     * la creamos en blanco — el siguiente sync llenará components y category.
     */
    protected function ingestTemplateUpdate(Channel $channel, NormalizedTemplateUpdate $update): void
    {
        $template = WaTemplate::withoutGlobalScopes()
            ->where('channel_id', $channel->id)
            ->where('name', $update->template_name)
            ->where('language', $update->language)
            ->first();

        if (! $template) {
            $template = new WaTemplate([
                'channel_id' => $channel->id,
                'name' => $update->template_name,
                'language' => $update->language,
                'status' => $update->status,
                'meta_template_id' => $update->meta_template_id,
                'rejected_reason' => $update->reason,
                'last_synced_at' => now(),
            ]);
            $template->workspace_id = $channel->workspace_id;
            $template->save();
        } else {
            $template->forceFill([
                'status' => $update->status,
                'meta_template_id' => $update->meta_template_id ?? $template->meta_template_id,
                'rejected_reason' => $update->reason,
                'last_synced_at' => now(),
            ])->save();
        }

        // Outbound webhooks: notifica a CRMs/integradores
        app(OutboundEventDispatcher::class)->templateStatusUpdated($template);
    }

    /**
     * WhatsApp identifica por teléfono; Instagram y Messenger no lo dan, así que ahí va por su id en ese canal
     * (si no, todos los que escriben sin teléfono terminarían siendo el mismo contacto).
     */
    protected function findContact(Channel $channel, NormalizedContact $c): ?Contact
    {
        $query = Contact::withoutGlobalScopes()->where('workspace_id', $channel->workspace_id);
        if ($c->phone) {
            return $query->where('phone', $c->phone)->first();
        }
        if ($c->external_id === '') {
            return null;
        }

        return $query->where("identifiers->{$channel->type}", $c->external_id)->first();
    }

    protected function upsertContact(Channel $channel, NormalizedContact $c): Contact
    {
        $profile = $this->profiles[$c->external_id] ?? [];
        $c->name ??= $profile['name'] ?? null;
        $c->avatar_url ??= $profile['avatar_url'] ?? null;

        $contact = $this->findContact($channel, $c);

        if (! $contact) {
            $contact = new Contact([
                'name' => $c->name,
                'phone' => $c->phone,
                'avatar_url' => $c->avatar_url,
                'identifiers' => [$channel->type => $c->external_id],
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);
            $contact->workspace_id = $channel->workspace_id;
            $contact->save();
        } else {
            $patch = [];
            if ($c->name && $contact->name !== $c->name) {
                $patch['name'] = $c->name;
            }
            if ($c->avatar_url && $contact->avatar_url !== $c->avatar_url) {
                $patch['avatar_url'] = $c->avatar_url;
            }
            $identifiers = $contact->identifiers ?? [];
            if (($identifiers[$channel->type] ?? null) !== $c->external_id) {
                $identifiers[$channel->type] = $c->external_id;
                $patch['identifiers'] = $identifiers;
            }
            $patch['last_seen_at'] = now();
            $contact->forceFill($patch)->save();
        }

        return $contact;
    }

    protected function upsertConversation(Channel $channel, Contact $contact, NormalizedMessage $msg): Conversation
    {
        $conv = Conversation::withoutGlobalScopes()
            ->where('workspace_id', $channel->workspace_id)
            ->where('channel_id', $channel->id)
            ->where('external_thread_id', $msg->external_thread_id)
            ->first();

        if ($conv) {
            // Chats de cuando todos los que escribían sin teléfono compartían contacto: la respuesta
            // sale hacia el contacto del chat, así que tiene que ser quien escribe.
            if ($conv->contact_id !== $contact->id && $msg->external_thread_id === $msg->contact->external_id) {
                $conv->forceFill(['contact_id' => $contact->id])->save();
            }

            return $conv;
        }

        $conv = new Conversation([
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'external_thread_id' => $msg->external_thread_id,
            'status' => Conversation::STATUS_OPEN,
            'last_message_at' => Carbon::parse($msg->timestamp),
            'unread_count' => 0,
            'metadata' => ['opened_via' => 'inbound', 'first_inbound_at' => $msg->timestamp],
        ]);
        $conv->workspace_id = $channel->workspace_id;
        $conv->save();

        return $conv;
    }
}
