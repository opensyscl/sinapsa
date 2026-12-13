<?php

namespace App\Channels\DTO;

use Spatie\LaravelData\Data;

/**
 * Reacción (o quitar la reacción) a un mensaje directo, ya sin el formato de Meta.
 */
class NormalizedReaction extends Data
{
    public function __construct(
        /** mid del mensaje al que se reacciona */
        public string $message_external_id,
        /** IGSID / PSID de quien reaccionó */
        public string $sender_external_id,
        /** contact = el cliente; account = la propia cuenta */
        public string $by,
        /** react | unreact */
        public string $action,
        /** Nombre que da Meta: love, like, laugh, wow, sad, angry, other… (null al quitar) */
        public ?string $reaction,
        public ?string $emoji,
        public string $timestamp,
        public array $raw = [],
    ) {}
}
