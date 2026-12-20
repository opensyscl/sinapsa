<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Salientes de WhatsApp: el cuerpo de un mensaje interactive (botones o lista, formato de Meta)
 * y el nombre con que llega un documento. `messages` está particionada: ADD COLUMN en la madre basta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->jsonb('interactive_payload')->nullable();
            $table->string('media_filename', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn(['interactive_payload', 'media_filename']);
        });
    }
};
