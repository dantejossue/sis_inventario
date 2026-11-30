<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bajas desde SIGA (diagnóstico 2026-11-30, §2, alternativa A).
 *
 * - activo.estado_siga = BAJA_EN_SIGA: SIGA dio de baja un activo que en
 *   GAPTI sigue vigente. La conciliación ya no aplica la baja sola: la OTI
 *   la registra en Bajas de Equipos.
 * - siga_sync_logs.activos_baja_en_siga: cuántos quedaron así en la corrida.
 */
return new class extends Migration
{
    private const ANTERIORES = "'NO_APLICA','PENDIENTE_ACTUALIZACION','REGISTRADO','OBSERVADO'";

    public function up(): void
    {
        DB::statement('ALTER TABLE activo MODIFY estado_siga ENUM(' . self::ANTERIORES . ",'BAJA_EN_SIGA') NOT NULL DEFAULT 'NO_APLICA'");

        Schema::table('siga_sync_logs', function (Blueprint $table) {
            $table->unsignedInteger('activos_baja_en_siga')->nullable()->after('activos_marcados_pendiente')
                ->comment('Activos vigentes en GAPTI que SIGA tiene de baja (estado_siga = BAJA_EN_SIGA)');
        });
    }

    public function down(): void
    {
        Schema::table('siga_sync_logs', function (Blueprint $table) {
            $table->dropColumn('activos_baja_en_siga');
        });

        // Un BAJA_EN_SIGA vuelve a lo más cercano que existía: un conflicto por revisar.
        DB::table('activo')->where('estado_siga', 'BAJA_EN_SIGA')->update(['estado_siga' => 'PENDIENTE_ACTUALIZACION']);
        DB::statement('ALTER TABLE activo MODIFY estado_siga ENUM(' . self::ANTERIORES . ") NOT NULL DEFAULT 'NO_APLICA'");
    }
};
