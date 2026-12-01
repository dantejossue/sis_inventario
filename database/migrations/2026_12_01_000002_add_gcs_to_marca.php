<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SIGA registra un All in One de la marca GCS (modelo PC27I712D1) que no
 * existía en GAPTI: quedaba sin marca y con un pendiente MARCA (diagnóstico
 * 2026-11-30, §4.4). Con la marca separada del modelo basta crear la marca;
 * el modelo queda como pendiente MODELO y el activo, REGISTRADO.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('marca')->where('nombre', 'GCS')->exists()) {
            return;
        }

        DB::table('marca')->insert(['nombre' => 'GCS', 'estado' => 'ACTIVO', 'creado_en' => now()]);
    }

    public function down(): void
    {
        $id = DB::table('marca')->where('nombre', 'GCS')->value('id_marca');
        if ($id === null) {
            return;
        }

        $enUso = DB::table('activo')->where('id_marca', $id)->exists()
            || DB::table('modelo')->where('id_marca', $id)->exists();

        if (! $enUso) {
            DB::table('marca')->where('id_marca', $id)->delete();
        }
    }
};
