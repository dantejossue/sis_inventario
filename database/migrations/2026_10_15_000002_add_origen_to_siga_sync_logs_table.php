<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La sincronización ya no solo corre por el scheduler nocturno: un
 * administrador puede lanzarla desde la pantalla de pendientes SIGA. Se
 * registra quién la lanzó y el estado EN_COLA (encolada, esperando al worker).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE siga_sync_logs MODIFY estado ENUM('EN_COLA','EN_CURSO','COMPLETADO','FALLIDO') NOT NULL DEFAULT 'EN_CURSO'");

        Schema::table('siga_sync_logs', function (Blueprint $table) {
            $table->enum('origen', ['PROGRAMADO', 'MANUAL'])->default('PROGRAMADO')->after('estado');
            $table->integer('lanzado_por')->nullable()->after('origen');
            $table->foreign('lanzado_por')->references('id_usuario')->on('usuarios')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('siga_sync_logs', function (Blueprint $table) {
            $table->dropForeign(['lanzado_por']);
            $table->dropColumn(['origen', 'lanzado_por']);
        });

        DB::table('siga_sync_logs')->where('estado', 'EN_COLA')->update(['estado' => 'FALLIDO']);
        DB::statement("ALTER TABLE siga_sync_logs MODIFY estado ENUM('EN_CURSO','COMPLETADO','FALLIDO') NOT NULL DEFAULT 'EN_CURSO'");
    }
};
