<?php

namespace App\Channels\DTO;

use Spatie\LaravelData\Data;

/**
 * Mención de la cuenta en una publicación o comentario ajeno (webhook `mentions`).
 * Meta solo manda los ids: el texto y el autor se piden aparte, si Instagram los da.
 */
class NormalizedMention extends Data
{
    public function __construct(
        public string $media_id,
        public ?string $comment_id,
        public string $timestamp,
        public array $raw = [],
    ) {}
}
