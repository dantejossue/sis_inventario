<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ubicaciones por código SIGA (diagnóstico 2026-11-30, §3.5).
 *
 * - ubicaciones.codigo_siga = "TIPO_UBICAC-COD_UBICAC" del ambiente en SIGA
 *   (PK de SIG_UBICAC_FISICA, único en todo el SIGA y sin sede). No es único
 *   en GAPTI: el mismo ambiente puede estar repetido en varias sedes. Lo
 *   rellena php artisan siga:codigos-ubicacion desde el espejo.
 * - siga_asset_snapshots.id_sede_siga = sede del bien según SIGA, solo como
 *   referencia: no se usa para resolver la ubicación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ubicaciones', function (Blueprint $table) {
            $table->string('codigo_siga', 20)->nullable()->after('codigo')
                ->comment('TIPO_UBICAC-COD_UBICAC del ambiente en SIGA; no único (un ambiente puede estar en varias sedes)');
            $table->index('codigo_siga');
        });

        Schema::table('siga_asset_snapshots', function (Blueprint $table) {
            $table->integer('id_sede_siga')->nullable()->after('id_responsable_siga')
                ->comment('Sede del bien según SIGA (SEDE+PLIEGO); solo referencia, no resuelve la ubicación');
        });

        Schema::table('siga_sync_logs', function (Blueprint $table) {
            $table->unsignedInteger('pendientes_cerrados')->nullable()->after('valores_pendientes_nuevos')
                ->comment('Pendientes que dejaron de aparecer en una corrida completa sin errores y se cerraron solos');
        });
    }

    public function down(): void
    {
        Schema::table('siga_sync_logs', function (Blueprint $table) {
            $table->dropColumn('pendientes_cerrados');
        });

        Schema::table('siga_asset_snapshots', function (Blueprint $table) {
            $table->dropColumn('id_sede_siga');
        });

        Schema::table('ubicaciones', function (Blueprint $table) {
            $table->dropIndex(['codigo_siga']);
            $table->dropColumn('codigo_siga');
        });
    }
};
