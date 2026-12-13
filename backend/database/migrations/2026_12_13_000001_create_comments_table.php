<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `comments` — comentarios de publicaciones y reels de Instagram.
 *
 * Aparte de `messages` a propósito: un comentario es público, cuelga de una
 * publicación (media) y no de una conversación, y tiene acciones propias
 * (responder en público, responder por privado, ocultar, borrar).
 *
 * direction=inbound  → lo escribió otra persona en una publicación de la cuenta.
 * direction=outbound → respuesta que mandó la cuenta desde Sinapsa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            // Respuesta nuestra: a qué comentario de Sinapsa responde
            $table->foreignId('parent_id')->nullable()->constrained('comments')->nullOnDelete();

            $table->string('direction', 16);
            // id del comentario en Instagram; null mientras una respuesta está en cola
            $table->string('external_id')->nullable();
            // Si es una respuesta dentro de un hilo de Instagram, el id del comentario de arriba
            $table->string('parent_external_id')->nullable();
            $table->string('media_id')->nullable()->index();
            // FEED, REELS, AD, STORY…
            $table->string('media_type', 32)->nullable();

            $table->string('author_external_id')->nullable();
            $table->string('author_username')->nullable();
            $table->text('text')->nullable();

            // queued | sent | received | failed — y aparte, si está oculto o borrado
            $table->string('status', 16);
            $table->timestamp('hidden_at')->nullable();
            $table->timestamp('deleted_at')->nullable();

            // Respuesta por mensaje directo (una sola por comentario, dentro de 7 días)
            $table->string('private_reply_status', 16)->nullable();
            $table->text('private_reply_text')->nullable();
            $table->string('private_reply_message_id')->nullable();
            $table->timestamp('private_reply_at')->nullable();

            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('commented_at')->nullable();
            $table->jsonb('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['channel_id', 'external_id']);
            $table->index(['workspace_id', 'channel_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comments');
    }
};
