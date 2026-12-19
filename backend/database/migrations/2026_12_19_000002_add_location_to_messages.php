<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ubicación que manda el contacto por WhatsApp: {lat, lng, name, address}.
 * `messages` está particionada: ADD COLUMN en la tabla madre llega a todas las particiones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->jsonb('location')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('location');
        });
    }
};
