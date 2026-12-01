<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un registro de SIGA (codigo_siga = SEC_EJEC-TIPO_MODALIDAD-SECUENCIA) es un
 * solo activo: el índice simple permitía duplicarlo (diagnóstico 2026-11-30,
 * §7). Varios NULL siguen permitidos (activos sin relación con SIGA).
 */
return new class extends Migration
{
    public function up(): void
    {
        $repetidos = DB::table('activo')
            ->selectRaw('codigo_siga, COUNT(*) AS n')
            ->whereNotNull('codigo_siga')
            ->groupBy('codigo_siga')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('n', 'codigo_siga');

        if ($repetidos->isNotEmpty()) {
            throw new RuntimeException('Hay codigo_siga repetidos en activo; resuélvelos antes de migrar: '
                . $repetidos->keys()->take(10)->implode(', '));
        }

        Schema::table('activo', function (Blueprint $table) {
            $table->dropIndex('activo_codigo_siga_index');
            $table->unique('codigo_siga', 'activo_codigo_siga_unique');
        });
    }

    public function down(): void
    {
        Schema::table('activo', function (Blueprint $table) {
            $table->dropUnique('activo_codigo_siga_unique');
            $table->index('codigo_siga', 'activo_codigo_siga_index');
        });
    }
};
