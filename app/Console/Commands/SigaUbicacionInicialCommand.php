<?php

namespace App\Console\Commands;

use App\Models\AuditoriaCambio;
use App\Services\Siga\SigaCorrespondenceResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Arranque (decisión 2026-12-06, opción b): a los bienes del SIGA que siguen
 * "Por ubicar" les pone como ubicación actual la que dice el SIGA, solo cuando
 * es clara:
 *  1. el snapshot ya tiene una ubicación de GAPTI resuelta por código, o
 *  2. el código de ambiente está repetido en varias sedes, pero en la sede que
 *     el SIGA le da al bien hay una sola ubicación con ese código.
 * Si no, el bien sigue por ubicar. Se corre UNA vez, después de la primera
 * siga:sync de una base nueva.
 *
 * No cambia la regla de siga:sync: los bienes que entren después siguen
 * llegando "Por ubicar" y los ubica TI. Nunca pisa una ubicación ya puesta.
 */
class SigaUbicacionInicialCommand extends Command
{
    protected $signature = 'siga:ubicacion-inicial
        {--dry-run : Muestra cuántos bienes ubicaría, sin escribir nada}';

    protected $description = 'Arranque: ubica los bienes "Por ubicar" en la ubicación que indica el SIGA, cuando es clara';

    private const MOTIVO = 'Ubicación inicial tomada del SIGA (arranque de GAPTI)';

    public function handle(): int
    {
        $porUbicarSiga = DB::table('activo as a')
            ->join('siga_asset_snapshots as sn', 'sn.id_activo', '=', 'a.id_activo')
            ->leftJoin('siga_patrimonio_ti as e', 'e.codigo_siga', '=', 'a.codigo_siga')
            ->whereNull('a.id_ubicacion_actual')
            ->whereNull('a.deleted_at')
            ->whereNotNull('a.codigo_siga')
            ->get(['a.id_activo', 'sn.id_ubicacion_siga', 'sn.id_sede_siga', 'e.tipo_ubicac', 'e.cod_ubicac']);

        // [codigo_siga|id_sede] => ids de ubicación con ese código en esa sede.
        $porCodigoYSede = DB::table('ubicaciones')->whereNotNull('codigo_siga')->where('estado', 'ACTIVO')
            ->get(['id_ubicacion', 'codigo_siga', 'id_sede'])
            ->groupBy(fn ($u) => $u->codigo_siga . '|' . $u->id_sede)
            ->map(fn ($g) => $g->pluck('id_ubicacion')->all());

        $candidatos = collect();
        foreach ($porUbicarSiga as $a) {
            $idUbicacion = $a->id_ubicacion_siga;
            if ($idUbicacion === null && $a->id_sede_siga !== null) {
                $codigo = SigaCorrespondenceResolver::codigoUbicacion($a->tipo_ubicac, $a->cod_ubicac);
                $enSede = $codigo === null ? [] : ($porCodigoYSede[$codigo . '|' . $a->id_sede_siga] ?? []);
                $idUbicacion = count($enSede) === 1 ? $enSede[0] : null;
            }
            if ($idUbicacion !== null) {
                $candidatos->push((object) ['id_activo' => $a->id_activo, 'id_ubicacion' => (int) $idUbicacion]);
            }
        }

        $sedes = DB::table('ubicaciones as u')->join('sedes as s', 's.id_sede', '=', 'u.id_sede')
            ->whereIn('u.id_ubicacion', $candidatos->pluck('id_ubicacion')->unique())
            ->pluck('s.nombre_sede', 'u.id_ubicacion');
        $candidatos->each(fn ($c) => $c->nombre_sede = $sedes[$c->id_ubicacion] ?? '—');

        $porUbicar = DB::table('activo')->whereNull('id_ubicacion_actual')->whereNull('deleted_at')->count();

        $this->table(['Sede', 'Bienes'], $candidatos->countBy('nombre_sede')->sortDesc()
            ->map(fn ($n, $sede) => [$sede, $n])->values());
        $this->line("Por ubicar hoy: {$porUbicar}. Se ubicarían: {$candidatos->count()}. "
            . 'Siguen por ubicar (el SIGA no indica una ubicación clara): ' . ($porUbicar - $candidatos->count()) . '.');

        if ($this->option('dry-run')) {
            $this->info('Prueba: no se guardó nada.');

            return self::SUCCESS;
        }

        $ubicados = 0;
        DB::transaction(function () use ($candidatos, &$ubicados): void {
            foreach ($candidatos as $c) {
                // whereNull otra vez: si entre tanto alguien lo ubicó, no se pisa.
                $cambio = DB::table('activo')->where('id_activo', $c->id_activo)->whereNull('id_ubicacion_actual')
                    ->update(['id_ubicacion_actual' => $c->id_ubicacion, 'actualizado_en' => now()]);
                if ($cambio > 0) {
                    $ubicados++;
                    AuditoriaCambio::registrar('ACTIVO', $c->id_activo, 'ACTUALIZAR',
                        ['id_ubicacion_actual' => null], ['id_ubicacion_actual' => $c->id_ubicacion], self::MOTIVO);
                }
            }
        });

        $this->info("Bienes ubicados: {$ubicados}.");

        return self::SUCCESS;
    }
}
