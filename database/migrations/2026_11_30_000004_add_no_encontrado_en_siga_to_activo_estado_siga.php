<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bienes que desaparecen del SIGA (diagnóstico 2026-11-30, §6).
 *
 * - activo.estado_siga = NO_ENCONTRADO_EN_SIGA: el activo tiene snapshot
 *   (SIGA lo trajo alguna vez) pero ya no está en el espejo. Nunca se da de
 *   baja por eso; si vuelve, la conciliación recalcula su estado.
 * - siga_sync_logs.activos_no_encontrados: cuántos quedaron así en la corrida.
 */
return new class extends Migration
{
    private const ANTERIORES = "'NO_APLICA','PENDIENTE_ACTUALIZACION','REGISTRADO','OBSERVADO','BAJA_EN_SIGA'";

    public function up(): void
    {
        DB::statement('ALTER TABLE activo MODIFY estado_siga ENUM(' . self::ANTERIORES . ",'NO_ENCONTRADO_EN_SIGA') NOT NULL DEFAULT 'NO_APLICA'");

        Schema::table('siga_sync_logs', function (Blueprint $table) {
            $table->unsignedInteger('activos_no_encontrados')->nullable()->after('activos_baja_en_siga')
                ->comment('Activos con snapshot cuyo bien ya no está en el espejo (estado_siga = NO_ENCONTRADO_EN_SIGA)');
        });
    }

    public function down(): void
    {
        Schema::table('siga_sync_logs', function (Blueprint $table) {
            $table->dropColumn('activos_no_encontrados');
        });

        // Lo más cercano que existía: un caso por revisar.
        DB::table('activo')->where('estado_siga', 'NO_ENCONTRADO_EN_SIGA')->update(['estado_siga' => 'PENDIENTE_ACTUALIZACION']);
        DB::statement('ALTER TABLE activo MODIFY estado_siga ENUM(' . self::ANTERIORES . ") NOT NULL DEFAULT 'NO_APLICA'");
    }
};
