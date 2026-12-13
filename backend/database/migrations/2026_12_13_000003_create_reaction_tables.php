<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reacciones.
 *
 * `media_stats`: última foto de me gusta y comentarios de cada publicación. Instagram no
 * avisa los me gusta, así que `instagram:poll-media` los revisa cada 10 min y compara.
 *
 * `reaction_events`: historial para el panel y la API (`GET /api/v1/reactions`):
 *   kind=message → alguien reaccionó a un mensaje directo (llega por webhook, al instante).
 *   kind=media   → cambiaron los me gusta o comentarios de una publicación (revisión cada 10 min).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->string('media_id');
            $table->string('product_type', 32)->nullable();
            $table->text('caption')->nullable();
            $table->text('permalink')->nullable();
            $table->text('thumbnail_url')->nullable();
            $table->unsignedInteger('like_count')->nullable();
            $table->unsignedInteger('comments_count')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('checked_at');
            $table->timestamps();

            $table->unique(['channel_id', 'media_id']);
        });

        Schema::create('reaction_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // message | media

            // kind=message
            $table->unsignedBigInteger('message_id')->nullable(); // messages está particionada: sin FK
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('action', 16)->nullable(); // react | unreact
            $table->string('by', 16)->nullable();     // contact | account
            $table->string('emoji', 32)->nullable();
            $table->string('reaction', 32)->nullable();

            // kind=media
            $table->string('media_id')->nullable();
            $table->unsignedInteger('like_count')->nullable();
            $table->integer('like_delta')->nullable();
            $table->unsignedInteger('comments_count')->nullable();
            $table->integer('comments_delta')->nullable();

            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['workspace_id', 'occurred_at']);
            $table->index(['channel_id', 'kind', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reaction_events');
        Schema::dropIfExists('media_stats');
    }
};
