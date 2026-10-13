<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SIGA registra las computadoras integradas en la familia 74-08-7868
 * "MONITOR CON PROCESADOR INTEGRADO". Hasta ahora siga:sync las mandaba a
 * "Monitor", que no lleva ficha técnica; son equipos de cómputo y la necesitan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('categoria_activo')->where('nombre', 'All in One')->exists()) {
            return;
        }

        DB::table('categoria_activo')->insert([
            'nombre' => 'All in One',
            'descripcion' => 'Computadora integrada (monitor con procesador integrado)',
            'icono' => 'bx-desktop',
            'requiere_ficha_tecnica' => true,
            'estado' => 'ACTIVO',
            'creado_en' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('categoria_activo')->where('nombre', 'All in One')->delete();
    }
};
