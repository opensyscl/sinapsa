<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publicaciones creadas por API en Instagram (imagen, carrusel, reel o historia).
 * Se publican en cola (PublishInstagramMedia): contenedores → esperar el video → publicar.
 *   queued → processing → published | failed
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16); // image | carousel | reel | story
            $table->text('caption')->nullable();
            // [{type: image|video, url, container_id}] en el orden pedido
            $table->jsonb('items');
            $table->boolean('share_to_feed')->default(true);
            $table->string('client_reference')->nullable();
            $table->string('status', 16)->default('queued');
            // Contenedor que se publica (el del carrusel o el único)
            $table->string('container_id')->nullable();
            $table->string('media_id')->nullable();
            $table->text('permalink')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedSmallInteger('error_retries')->default(0);
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'created_at']);
            $table->index(['channel_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('publications');
    }
};
