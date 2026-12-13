<?php

namespace App\Channels\DTO;

use Spatie\LaravelData\Data;

/**
 * Comentario entrante de una publicación, ya sin el formato de Meta.
 */
class NormalizedComment extends Data
{
    public function __construct(
        public string $external_id,
        public ?string $text,
        public ?string $author_external_id,
        public ?string $author_username,
        public ?string $media_id,
        public ?string $media_type,
        /** Si es respuesta dentro de un hilo, el comentario de arriba */
        public ?string $parent_external_id,
        public string $timestamp,
        public array $raw = [],
    ) {}
}
