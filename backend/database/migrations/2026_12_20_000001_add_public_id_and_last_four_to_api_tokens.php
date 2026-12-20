<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * ID público de cada clave (key_…, se puede mostrar y copiar) y sus últimos 4 caracteres
 * para la tabla del panel (sk_live_…AbCd). Las claves viejas no tienen last_four: el
 * plaintext no se guarda nunca, así que no se puede calcular.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_tokens', function (Blueprint $table) {
            $table->string('public_id', 32)->nullable()->unique();
            $table->string('last_four', 4)->nullable();
        });

        DB::table('api_tokens')->whereNull('public_id')->orderBy('id')->each(function ($row) {
            DB::table('api_tokens')->where('id', $row->id)->update(['public_id' => 'key_' . Str::random(16)]);
        });
    }

    public function down(): void
    {
        Schema::table('api_tokens', function (Blueprint $table) {
            $table->dropUnique(['public_id']);
            $table->dropColumn(['public_id', 'last_four']);
        });
    }
};
