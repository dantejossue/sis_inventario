<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * tipo_colaborador pasa de categoría funcional (ADMINISTRATIVO, DOCENTE, …) a
 * condición laboral, que es lo que trae el padrón real cargado desde SIGA
 * (colaboradores_insert_full.sql). Antes ese cambio venía como un ALTER suelto
 * dentro del insert; aquí queda versionado.
 *
 * Los valores antiguos no tienen equivalencia 1-a-1: las filas existentes se
 * llevan al default ('Nombrado') y deben revisarse a mano si las hubiera.
 */
return new class extends Migration
{
    private const NUEVOS = "'Personal externo','Destacado externo','Contrato plazo fijo','Contrato plazo indeterminado','Nombrado','Contrato-CAS'";
    private const ANTIGUOS = "'ADMINISTRATIVO','DOCENTE','TECNICO','PRACTICANTE','EXTERNO'";

    public function up(): void
    {
        // 1) Enum unión para no perder filas durante la conversión.
        DB::statement('ALTER TABLE colaboradores MODIFY tipo_colaborador ENUM(' . self::ANTIGUOS . ',' . self::NUEVOS . ") NOT NULL DEFAULT 'Nombrado'");
        DB::table('colaboradores')
            ->whereIn('tipo_colaborador', ['ADMINISTRATIVO', 'DOCENTE', 'TECNICO', 'PRACTICANTE'])
            ->update(['tipo_colaborador' => 'Nombrado']);
        DB::table('colaboradores')
            ->where('tipo_colaborador', 'EXTERNO')
            ->update(['tipo_colaborador' => 'Personal externo']);

        // 2) Enum definitivo.
        DB::statement('ALTER TABLE colaboradores MODIFY tipo_colaborador ENUM(' . self::NUEVOS . ") NOT NULL DEFAULT 'Nombrado'");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE colaboradores MODIFY tipo_colaborador ENUM(' . self::ANTIGUOS . ',' . self::NUEVOS . ") NOT NULL DEFAULT 'ADMINISTRATIVO'");
        DB::table('colaboradores')
            ->whereIn('tipo_colaborador', ['Personal externo', 'Destacado externo'])
            ->update(['tipo_colaborador' => 'EXTERNO']);
        DB::table('colaboradores')
            ->whereNotIn('tipo_colaborador', ['ADMINISTRATIVO', 'DOCENTE', 'TECNICO', 'PRACTICANTE', 'EXTERNO'])
            ->update(['tipo_colaborador' => 'ADMINISTRATIVO']);
        DB::statement('ALTER TABLE colaboradores MODIFY tipo_colaborador ENUM(' . self::ANTIGUOS . ") NOT NULL DEFAULT 'ADMINISTRATIVO'");
    }
};
