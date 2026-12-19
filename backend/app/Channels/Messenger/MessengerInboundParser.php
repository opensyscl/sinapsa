<?php

namespace App\Channels\Messenger;

use App\Channels\DTO\InboundParseResult;
use App\Channels\DTO\NormalizedContact;
use App\Channels\DTO\NormalizedMedia;
use App\Channels\DTO\NormalizedMessage;
use App\Channels\DTO\NormalizedReaction;
use App\Channels\Enums\ChannelType;
use App\Channels\Enums\MessageDirection;
use App\Channels\Enums\MessageType;
use Carbon\Carbon;

/**
 * Parser de webhooks Facebook Messenger.
 *
 * Shape Meta:
 *   payload.object = "page"
 *   payload.entry[].id                       → page_id (channel.external_id)
 *   payload.entry[].messaging[]              → eventos
 *   payload.entry[].messaging[].sender.id    → PSID del contacto
 *   payload.entry[].messaging[].message.mid  → message id
 *
 * Estructura casi idéntica a Instagram. La diferencia clave:
 *  - El external_thread_id es el PSID (sender.id en inbound).
 *  - Ventana 7 días (vs 24h IG).
 *  - Mensaje template con tags HUMAN_AGENT permite extender la ventana.
 */
class MessengerInboundParser
{
    public function parse(array $payload): InboundParseResult
    {
        $messages = [];
        $statuses = [];
        $reactions = [];
        $channelExternalId = null;

        foreach ($payload['entry'] ?? [] as $entry) {
            $channelExternalId ??= isset($entry['id']) ? (string) $entry['id'] : null;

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
                    $messages[] = $this->parseMessageEvent($event);
                }
                // delivery / read events: para MVP no los procesamos ya que Messenger
                // no asocia un mid concreto en los eventos de read (timestamp watermark).
            }
        }

        return new InboundParseResult(
            channel_external_id: (string) ($channelExternalId ?? ''),
            messages: $messages,
            statuses: $statuses,
            reactions: $reactions,
        );
    }

    protected function parseMessageEvent(array $event): NormalizedMessage
    {
        $senderId = (string) data_get($event, 'sender.id', '');
        $contact = new NormalizedContact(
            external_id: $senderId,
            name: null,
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
                external_id: (string) data_get($first, 'payload.url', ''),
                mime_type: null,
                url: data_get($first, 'payload.url'),
            );
        }

        return new NormalizedMessage(
            channel_type: ChannelType::Messenger,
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
            'location' => MessageType::Location,
            default => MessageType::Unknown,
        };
    }

    protected function parseTimestamp(mixed $ts): string
    {
        if (! $ts) {
            return now()->toIso8601String();
        }

        return Carbon::createFromTimestampMs((int) $ts)->toIso8601String();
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
