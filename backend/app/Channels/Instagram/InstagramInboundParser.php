<?php

namespace App\Channels\Instagram;

use App\Channels\DTO\InboundParseResult;
use App\Channels\DTO\NormalizedComment;
use App\Channels\DTO\NormalizedContact;
use App\Channels\DTO\NormalizedMedia;
use App\Channels\DTO\NormalizedMention;
use App\Channels\DTO\NormalizedMessage;
use App\Channels\DTO\NormalizedReaction;
use App\Channels\Enums\ChannelType;
use App\Channels\Enums\MessageDirection;
use App\Channels\Enums\MessageType;
use Carbon\Carbon;

/**
 * Parser de webhooks Instagram Messaging.
 *
 * Shape Meta:
 *   payload.object = "instagram"
 *   payload.entry[].id                       → ig_user_id (channel.external_id)
 *   payload.entry[].messaging[]              → eventos
 *   payload.entry[].messaging[].sender.id    → IGSID del contacto
 *   payload.entry[].messaging[].message.mid  → message id
 *   payload.entry[].messaging[].message.text → texto
 *   payload.entry[].messaging[].message.attachments[] → media (image/video/audio/file/share)
 *   payload.entry[].messaging[].read         → status read del último msg outbound
 *   payload.entry[].messaging[].postback     → quick reply / icebreaker
 *   payload.entry[].changes[] field=comments|live_comments → comentario en una publicación:
 *     value.id, value.text, value.from{id,username}, value.media{id,media_product_type}, value.parent_id
 *   payload.entry[].changes[] field=mentions → @mención en una publicación o comentario ajeno:
 *     value.media_id, value.comment_id (solo si fue en un comentario)
 *
 * Diferencias importantes con WA Cloud:
 *  - El "external_thread_id" es el IGSID del contacto (no hay phone).
 *  - IG no manda "delivered" como status separado (solo read).
 *  - No hay templates aprobadas — los mensajes son texto/media libres dentro
 *    de la ventana 24h. Para fuera de ventana hay tags HUMAN_AGENT (en outbound).
 */
class InstagramInboundParser
{
    public function parse(array $payload): InboundParseResult
    {
        $messages = [];
        $statuses = [];
        $reactions = [];
        $comments = [];
        $mentions = [];
        $channelExternalId = null;

        foreach ($payload['entry'] ?? [] as $entry) {
            $channelExternalId ??= isset($entry['id']) ? (string) $entry['id'] : null;

            foreach ($entry['changes'] ?? [] as $change) {
                if (in_array($change['field'] ?? null, ['comments', 'live_comments'], true)) {
                    $comment = $this->parseComment($change['value'] ?? [], (string) ($entry['id'] ?? ''), $entry['time'] ?? null);
                    if ($comment) {
                        $comments[] = $comment;
                    }
                }
                if (($change['field'] ?? null) === 'mentions' && ($mediaId = data_get($change, 'value.media_id'))) {
                    $commentId = data_get($change, 'value.comment_id');
                    $mentions[] = new NormalizedMention(
                        media_id: (string) $mediaId,
                        comment_id: $commentId !== null ? (string) $commentId : null,
                        timestamp: $this->parseTimestamp($entry['time'] ?? null),
                        raw: (array) ($change['value'] ?? []),
                    );
                }
            }

            foreach ($entry['messaging'] ?? [] as $event) {
                // Eco de un mensaje que mandó la propia cuenta (desde Sinapsa u otra app): no es entrante
                if (! empty($event['message']['is_echo'])) {
                    continue;
                }

                if (! empty($event['reaction'])) {
                    if ($reaction = $this->parseReaction($event, (string) ($entry['id'] ?? ''))) {
                        $reactions[] = $reaction;
                    }
                    continue;
                }

                if (! empty($event['message'])) {
                    $messages[] = $this->parseMessageEvent($event, $channelExternalId);
                    continue;
                }

                if (! empty($event['read'])) {
                    // No tenemos un wamid en IG; el "read" se asocia al thread,
                    // pero Sinapsa no aplica status read a un message concreto desde IG
                    // hasta que tenga el mid en el evento. De momento lo logueamos solo.
                    continue;
                }
            }
        }

        return new InboundParseResult(
            channel_external_id: (string) ($channelExternalId ?? ''),
            messages: $messages,
            statuses: $statuses,
            reactions: $reactions,
            comments: $comments,
            mentions: $mentions,
        );
    }

    /**
     * Null si no hay id o si lo escribió la propia cuenta (sus respuestas ya las guarda Sinapsa).
     */
    protected function parseComment(array $value, string $accountId, mixed $time): ?NormalizedComment
    {
        $id = (string) data_get($value, 'id', '');
        $authorId = data_get($value, 'from.id');
        if ($id === '' || ($authorId !== null && (string) $authorId === $accountId)) {
            return null;
        }

        return new NormalizedComment(
            external_id: $id,
            text: data_get($value, 'text'),
            author_external_id: $authorId !== null ? (string) $authorId : null,
            author_username: data_get($value, 'from.username'),
            media_id: data_get($value, 'media.id') !== null ? (string) data_get($value, 'media.id') : null,
            media_type: data_get($value, 'media.media_product_type'),
            parent_external_id: data_get($value, 'parent_id') !== null ? (string) data_get($value, 'parent_id') : null,
            // entry.time llega en segundos
            timestamp: $time ? Carbon::createFromTimestamp((int) $time)->toIso8601String() : now()->toIso8601String(),
            raw: $value,
        );
    }

    protected function parseMessageEvent(array $event, ?string $channelExternalId): NormalizedMessage
    {
        $senderId = (string) data_get($event, 'sender.id', '');
        $contact = new NormalizedContact(
            external_id: $senderId,
            name: null, // IG no manda nombre en webhook — lo obtenemos por API aparte (Fase futura)
            phone: null,
        );

        $msg = $event['message'] ?? [];
        $type = $this->mapType($msg);
        $body = data_get($msg, 'text');
        $media = null;

        $attachments = $msg['attachments'] ?? [];
        if (! empty($attachments) && $type !== MessageType::Text) {
            $first = $attachments[0];
            $media = new NormalizedMedia(
                external_id: (string) data_get($first, 'payload.url', data_get($first, 'payload.id', '')),
                mime_type: null, // IG no lo devuelve directamente
                url: data_get($first, 'payload.url'),
            );
        }

        return new NormalizedMessage(
            channel_type: ChannelType::Instagram,
            direction: MessageDirection::Inbound,
            type: $type,
            contact: $contact,
            external_thread_id: $senderId,
            timestamp: $this->parseTimestamp($event['timestamp'] ?? null),
            external_id: data_get($msg, 'mid'),
            body: $body,
            media: $media,
            // Tocó un botón de respuesta rápida: el texto es el título y aquí va el payload
            quick_reply_payload: data_get($msg, 'quick_reply.payload'),
            raw: $event,
        );
    }

    protected function mapType(array $msg): MessageType
    {
        if (! empty($msg['text'])) {
            return MessageType::Text;
        }
        $first = $msg['attachments'][0] ?? null;
        $kind = $first['type'] ?? null;

        return match ($kind) {
            'image' => MessageType::Image,
            'video' => MessageType::Video,
            'audio' => MessageType::Audio,
            'file' => MessageType::Document,
            'story_mention', 'story_reply', 'share', 'ig_reel' => MessageType::Image,
            default => MessageType::Unknown,
        };
    }

    protected function parseTimestamp(mixed $ts): string
    {
        if (! $ts) {
            return now()->toIso8601String();
        }
        // Meta manda milisegundos en messaging[] y a veces segundos en entry.time de changes[]
        $ts = (int) $ts;

        return ($ts < 100_000_000_000 ? Carbon::createFromTimestamp($ts) : Carbon::createFromTimestampMs($ts))->toIso8601String();
    }
    /** messaging[].reaction → reacción o quitar la reacción. Null si falta el mid. */
    protected function parseReaction(array $event, string $accountId): ?NormalizedReaction
    {
        $r = $event['reaction'];
        $mid = (string) ($r['mid'] ?? '');
        $sender = (string) data_get($event, 'sender.id', '');
        if ($mid === '' || $sender === '') {
            return null;
        }
        $action = ($r['action'] ?? 'react') === 'unreact' ? 'unreact' : 'react';

        return new NormalizedReaction(
            message_external_id: $mid,
            sender_external_id: $sender,
            by: $sender === $accountId ? 'account' : 'contact',
            action: $action,
            reaction: $action === 'react' ? ($r['reaction'] ?? null) : null,
            emoji: $action === 'react' ? ($r['emoji'] ?? null) : null,
            timestamp: Carbon::createFromTimestampMs((int) ($event['timestamp'] ?? now()->getTimestampMs()))->toIso8601String(),
            raw: $event,
        );
    }
}
