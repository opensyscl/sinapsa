<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menciones de una cuenta de Instagram (@cuenta).
 *   kind=caption → la etiquetaron en el texto de una publicación ajena.
 *   kind=comment → la etiquetaron en un comentario de una publicación ajena.
 *   kind=story   → la etiquetaron en una historia (llega como mensaje directo).
 * Las menciones en publicaciones propias llegan como comentarios normales (comment.received).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mentions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            // Evita duplicar si Meta repite el aviso: kind:media_id:comment_id o story:mid
            $table->string('dedupe_key');
            $table->string('media_id')->nullable();
            $table->string('comment_id')->nullable();
            $table->unsignedBigInteger('message_id')->nullable(); // messages está particionada: sin FK
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('author_username')->nullable();
            $table->text('text')->nullable();
            $table->text('permalink')->nullable();
            $table->text('media_url')->nullable();
            $table->timestamp('mentioned_at');
            $table->jsonb('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['channel_id', 'dedupe_key']);
            $table->index(['workspace_id', 'mentioned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mentions');
    }
};
