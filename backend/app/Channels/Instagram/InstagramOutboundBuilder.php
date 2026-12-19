<?php

namespace App\Channels\Instagram;

use App\Channels\DTO\NormalizedMessage;
use App\Channels\Enums\MessageType;
use InvalidArgumentException;

/**
 * Construye el body para POST /{ig_user_id}/messages.
 *
 * Shape Instagram:
 *   {
 *     "recipient": { "id": "IGSID" },
 *     "message":   { ... según tipo ... }
 *   }
 *
 * Tipos: text (con quick_replies opcionales), image, video y audio (por URL).
 * Documentos, stickers y plantillas no: el job marca unsupported_message_type.
 */
class InstagramOutboundBuilder
{
    public function build(NormalizedMessage $msg): array
    {
        $base = [
            'recipient' => ['id' => $msg->contact->external_id],
        ];

        return match ($msg->type) {
            MessageType::Text => $base + [
                'message' => ['text' => (string) ($msg->body ?? '')] + $this->quickReplies($msg),
            ],
            MessageType::Image, MessageType::Video, MessageType::Audio => $base + [
                'message' => [
                    'attachment' => [
                        'type' => $msg->type->value,
                        'payload' => array_filter([
                            'url' => $msg->media?->url,
                            'is_reusable' => true,
                        ]),
                    ],
                ],
            ],
            default => throw new InvalidArgumentException(
                "Instagram outbound: tipo no soportado [{$msg->type->value}]."
            ),
        };
    }

    /** Botones de respuesta rápida: Instagram y Messenger usan la misma forma. */
    protected function quickReplies(NormalizedMessage $msg): array
    {
        if (empty($msg->quick_replies)) {
            return [];
        }

        return ['quick_replies' => array_map(fn (array $q) => [
            'content_type' => 'text',
            'title' => (string) $q['title'],
            'payload' => (string) $q['payload'],
        ], $msg->quick_replies)];
    }
}
