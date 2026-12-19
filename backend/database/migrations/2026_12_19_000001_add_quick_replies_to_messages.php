<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Respuestas rápidas (Instagram y Messenger).
 *   quick_replies        → saliente: botones que se ofrecen [{title, payload}].
 *   quick_reply_payload  → entrante: el payload del botón que tocó el contacto.
 * `messages` está particionada: ADD COLUMN en la tabla madre llega a todas las particiones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->jsonb('quick_replies')->nullable();
            $table->text('quick_reply_payload')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn(['quick_replies', 'quick_reply_payload']);
        });
    }
};
