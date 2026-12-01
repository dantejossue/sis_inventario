<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 SIGA: separar Categoría, Marca y Modelo (diagnóstico 2026-11-30, §4.3).
 *
 * Antes la marca solo existía a través del modelo, así que un bien con marca
 * conocida y modelo desconocido apuntaba al modelo de relleno "SIN MODELO" de
 * su marca. Ahora:
 *
 * - activo.id_marca es un dato propio del activo.
 * - activo.id_modelo es opcional y, si existe, debe ser de esa marca: FK
 *   compuesta (id_modelo, id_marca) → modelo(id_modelo, id_marca) más un CHECK
 *   que impide un modelo sin marca (la FK no se comprueba si una columna es NULL).
 *   MySQL no admite CHECK sobre columnas con FK en CASCADE/SET NULL, así que
 *   las FK quedan en RESTRICT: no se puede borrar un modelo ni una marca en uso,
 *   ni cambiar la marca de un modelo que tiene activos.
 * - modelo.id_categoria queda solo como sugerencia; el nombre del modelo es
 *   único por marca.
 * - Los modelos de relleno se borran: sus activos conservan la marca y quedan
 *   sin modelo.
 * - estado_siga: REGISTRADO = categoría + marca (el modelo deja de contar).
 */
return new class extends Migration
{
    private const RELLENO = 'SIN MODELO';

    public function up(): void
    {
        $this->verificarSinDuplicados();

        Schema::table('activo', function (Blueprint $table) {
            $table->unsignedInteger('id_marca')->nullable()->after('id_modelo');
        });

        DB::transaction(function () {
            // Todos los activos con modelo (real o relleno) toman la marca del modelo.
            DB::update('UPDATE activo a JOIN modelo m ON m.id_modelo = a.id_modelo SET a.id_marca = m.id_marca');

            // Los del relleno se quedan con la marca y sin modelo; luego se borra el relleno.
            $rellenos = DB::table('modelo')->whereRaw('UPPER(TRIM(nombre)) = ?', [self::RELLENO])->pluck('id_modelo');
            DB::table('activo')->whereIn('id_modelo', $rellenos)->update(['id_modelo' => null]);
            DB::table('siga_pendientes')->where('tipo', 'MODELO')->whereIn('id_destino_resuelto', $rellenos)
                ->update(['id_destino_resuelto' => null]);
            DB::table('modelo')->whereIn('id_modelo', $rellenos)->delete();

            // Nueva regla: lo que solo estaba OBSERVADO por el modelo pasa a REGISTRADO.
            DB::table('activo')
                ->where('estado_siga', 'OBSERVADO')
                ->whereNotNull('id_categoria')
                ->whereNotNull('id_marca')
                ->update(['estado_siga' => 'REGISTRADO']);
        });

        // Primero el índice nuevo: el viejo sostiene la FK modelo.id_marca.
        Schema::table('modelo', function (Blueprint $table) {
            $table->unique(['id_marca', 'nombre'], 'modelo_id_marca_nombre_unique');
            $table->unique(['id_modelo', 'id_marca'], 'modelo_id_modelo_id_marca_unique');
        });
        Schema::table('modelo', function (Blueprint $table) {
            $table->dropUnique('modelo_id_marca_id_categoria_nombre_unique');
        });

        Schema::table('activo', function (Blueprint $table) {
            $table->dropForeign('activo_id_modelo_foreign');
            $table->index(['id_modelo', 'id_marca'], 'activo_id_modelo_id_marca_index');
            $table->index('id_marca', 'activo_id_marca_index');

            $table->foreign('id_marca', 'activo_id_marca_foreign')
                ->references('id_marca')->on('marca')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['id_modelo', 'id_marca'], 'activo_modelo_de_su_marca_foreign')
                ->references(['id_modelo', 'id_marca'])->on('modelo')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement('ALTER TABLE activo ADD CONSTRAINT activo_modelo_requiere_marca_check CHECK (id_modelo IS NULL OR id_marca IS NOT NULL)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE activo DROP CHECK activo_modelo_requiere_marca_check');

        Schema::table('activo', function (Blueprint $table) {
            $table->dropForeign('activo_modelo_de_su_marca_foreign');
            $table->dropForeign('activo_id_marca_foreign');
            $table->dropIndex('activo_id_modelo_id_marca_index');
            $table->dropIndex('activo_id_marca_index');
        });

        Schema::table('modelo', function (Blueprint $table) {
            $table->unique(['id_marca', 'id_categoria', 'nombre'], 'modelo_id_marca_id_categoria_nombre_unique');
        });
        Schema::table('modelo', function (Blueprint $table) {
            $table->dropUnique('modelo_id_marca_nombre_unique');
            $table->dropUnique('modelo_id_modelo_id_marca_unique');
        });

        DB::transaction(function () {
            // Los activos con marca y sin modelo vuelven al relleno de su marca.
            $marcas = DB::table('activo')->whereNull('id_modelo')->whereNotNull('id_marca')->distinct()->pluck('id_marca');
            foreach ($marcas as $idMarca) {
                $idRelleno = DB::table('modelo')->where('id_marca', $idMarca)->where('nombre', self::RELLENO)->value('id_modelo')
                    ?? DB::table('modelo')->insertGetId([
                        'id_marca' => $idMarca,
                        'nombre' => self::RELLENO,
                        'descripcion' => 'Modelo no informado en SIGA',
                        'estado' => 'ACTIVO',
                        'creado_en' => now(),
                    ]);

                DB::table('activo')->whereNull('id_modelo')->where('id_marca', $idMarca)->update(['id_modelo' => $idRelleno]);

                // Regla anterior: el relleno deja el activo vigente de SIGA en OBSERVADO.
                DB::table('activo')
                    ->where('id_modelo', $idRelleno)
                    ->where('estado_siga', 'REGISTRADO')
                    ->whereNotNull('codigo_siga')
                    ->where('situacion_actual', '!=', 'DADO_DE_BAJA')
                    ->update(['estado_siga' => 'OBSERVADO']);
            }
        });

        Schema::table('activo', function (Blueprint $table) {
            $table->dropColumn('id_marca');
            $table->foreign('id_modelo', 'activo_id_modelo_foreign')
                ->references('id_modelo')->on('modelo')->nullOnDelete();
        });
    }

    /** El índice único nuevo (id_marca, nombre) fallaría a medias: se comprueba antes de tocar nada. */
    private function verificarSinDuplicados(): void
    {
        $duplicados = DB::table('modelo')
            ->selectRaw('id_marca, UPPER(TRIM(nombre)) AS nombre, COUNT(*) AS n, GROUP_CONCAT(id_modelo) AS ids')
            ->whereRaw('UPPER(TRIM(nombre)) <> ?', [self::RELLENO])
            ->groupByRaw('id_marca, UPPER(TRIM(nombre))')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicados->isNotEmpty()) {
            $detalle = $duplicados->map(fn ($d) => "marca {$d->id_marca} '{$d->nombre}' (ids {$d->ids})")->implode('; ');

            throw new RuntimeException("Hay modelos repetidos por marca; fusiónalos antes de migrar: {$detalle}");
        }
    }
};
