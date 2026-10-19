<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * GAPTI deja de controlar software y licencias (familias SIGA 14-04-0003 y
 * 14-04-0004): siga:sync ya no los lee y aquí se borran los que trajo.
 *
 * Ninguno tiene actividad propia de GAPTI (movimientos, mantenimientos, bajas,
 * fichas); snapshots SIGA e historial de condición se van en cascada.
 * También se borran sus modelos, el modelo genérico "SIN MODELO" de sus marcas
 * y las marcas que quedan sin modelos (ESET, Malwarebytes...). Las marcas que
 * además tienen equipos (Microsoft, Barracuda) se conservan.
 *
 * Los campos "Licencia Office" y "Antivirus" de la ficha técnica no se tocan:
 * describen el equipo, no son activos.
 */
return new class extends Migration
{
    private const CATEGORIA = 'SOFTWARE/LICENCIA';

    public function up(): void
    {
        $idCategoria = DB::table('categoria_activo')
            ->whereRaw('UPPER(TRIM(nombre)) = ?', [self::CATEGORIA])
            ->value('id_categoria');
        if (! $idCategoria) {
            return;
        }

        DB::transaction(function () use ($idCategoria) {
            $activos = DB::table('activo')
                ->leftJoin('modelo', 'modelo.id_modelo', '=', 'activo.id_modelo')
                ->where(fn ($q) => $q->where('activo.id_categoria', $idCategoria)
                    ->orWhere(fn ($q) => $q->whereNull('activo.id_categoria')
                        ->where('modelo.id_categoria', $idCategoria)))
                ->select('activo.id_activo', 'modelo.id_marca');

            $idsMarca = (clone $activos)->whereNotNull('modelo.id_marca')
                ->distinct()->pluck('modelo.id_marca')
                ->merge(DB::table('modelo')->where('id_categoria', $idCategoria)->pluck('id_marca'))
                ->unique()->values();

            (clone $activos)->pluck('activo.id_activo')
                ->chunk(1000)
                ->each(fn ($ids) => DB::table('activo')->whereIn('id_activo', $ids)->delete());

            $sinActivos = fn ($q) => $q->whereNotExists(fn ($s) => $s->from('activo')
                ->whereColumn('activo.id_modelo', 'modelo.id_modelo'));

            DB::table('modelo')->where('id_categoria', $idCategoria)->where($sinActivos)->delete();
            DB::table('modelo')
                ->whereIn('id_marca', $idsMarca)
                ->whereRaw('UPPER(TRIM(nombre)) = ?', ['SIN MODELO'])
                ->where($sinActivos)
                ->delete();

            DB::table('marca')
                ->whereIn('id_marca', $idsMarca)
                ->whereNotExists(fn ($s) => $s->from('modelo')->whereColumn('modelo.id_marca', 'marca.id_marca'))
                ->delete();

            $enUso = DB::table('activo')->where('id_categoria', $idCategoria)->exists()
                || DB::table('modelo')->where('id_categoria', $idCategoria)->exists();
            if (! $enUso) {
                DB::table('categoria_activo')->where('id_categoria', $idCategoria)->delete();
            }
        });
    }

    public function down(): void
    {
        // Borrado de datos sin vuelta atrás automática:
        // restaurar backups/gapti_pre_quitar_software_2026-10-19.sql.
    }
};
