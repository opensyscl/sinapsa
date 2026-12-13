<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reacciones a un mensaje (Instagram y Messenger): [{by, emoji, reaction, reacted_at}].
 * by = contact (el cliente) o account (la propia cuenta, desde la app de Instagram).
 * Una por cada lado: reaccionar de nuevo reemplaza, quitarla la borra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->jsonb('reactions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('reactions');
        });
    }
};
