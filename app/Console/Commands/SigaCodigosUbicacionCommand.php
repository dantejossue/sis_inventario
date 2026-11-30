<?php

namespace App\Console\Commands;

use App\Services\Siga\SigaCorrespondenceResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Rellena ubicaciones.codigo_siga ("TIPO_UBICAC-COD_UBICAC") con el código del
 * ambiente en SIGA, buscando el nombre de cada ubicación GAPTI entre los
 * textos de ambiente de la tabla espejo (misma normalización que el resolver).
 *
 * Solo rellena ubicaciones sin código: nunca sobrescribe uno ya puesto. Un
 * texto que en el espejo tiene más de un código no se asigna: se lista para
 * resolverlo a mano. Se puede volver a correr cuando cambie el espejo.
 */
class SigaCodigosUbicacionCommand extends Command
{
    protected $signature = 'siga:codigos-ubicacion
        {--dry-run : Muestra qué asignaría sin escribir nada}';

    protected $description = 'Rellena ubicaciones.codigo_siga desde la tabla espejo SIGA, por texto del ambiente';

    public function handle(): int
    {
        $codigosPorTexto = $this->codigosPorTexto();

        if ($codigosPorTexto === []) {
            $this->error('La tabla espejo siga_patrimonio_ti está vacía; ejecuta primero php artisan siga:extraer.');

            return self::FAILURE;
        }

        $ubicaciones = DB::table('ubicaciones as u')
            ->join('sedes as s', 's.id_sede', '=', 'u.id_sede')
            ->whereNull('u.codigo_siga')
            ->orderBy('u.id_ubicacion')
            ->get(['u.id_ubicacion', 'u.nombre', 's.nombre_sede']);

        $asignar = [];
        $ambiguas = [];
        $sinCoincidencia = [];

        foreach ($ubicaciones as $u) {
            $codigos = $codigosPorTexto[SigaCorrespondenceResolver::normalizar($u->nombre)] ?? [];

            match (count($codigos)) {
                0 => $sinCoincidencia[] = [$u->id_ubicacion, $u->nombre, $u->nombre_sede],
                1 => $asignar[$u->id_ubicacion] = array_key_first($codigos),
                default => $ambiguas[] = [
                    $u->id_ubicacion, $u->nombre, $u->nombre_sede,
                    collect($codigos)->map(fn ($bienes, $codigo) => "{$codigo} ({$bienes} bienes)")->implode(', '),
                ],
            };
        }

        if (! $this->option('dry-run')) {
            DB::transaction(function () use ($asignar): void {
                foreach ($asignar as $idUbicacion => $codigo) {
                    DB::table('ubicaciones')
                        ->where('id_ubicacion', $idUbicacion)
                        ->whereNull('codigo_siga')
                        ->update(['codigo_siga' => $codigo]);
                }
            });
        }

        $yaTenian = DB::table('ubicaciones')->whereNotNull('codigo_siga')->count() - ($this->option('dry-run') ? 0 : count($asignar));

        $this->table(['Resultado', 'Ubicaciones'], [
            ['Ya tenían código (no se tocan)', $yaTenian],
            [$this->option('dry-run') ? 'Se asignaría código' : 'Código asignado', count($asignar)],
            ['Texto con 2+ códigos en SIGA (resolver a mano)', count($ambiguas)],
            ['Sin coincidencia en el espejo', count($sinCoincidencia)],
        ]);

        if ($ambiguas !== []) {
            $this->warn('Estas ubicaciones tienen un texto que en SIGA corresponde a más de un ambiente. Asigna el código a mano:');
            $this->table(['id_ubicacion', 'Nombre', 'Sede', 'Códigos SIGA'], $ambiguas);
        }

        if ($sinCoincidencia !== [] && $this->output->isVerbose()) {
            $this->table(['id_ubicacion', 'Nombre', 'Sede'], $sinCoincidencia);
        }

        return self::SUCCESS;
    }

    /** @return array<string, array<string, int>> texto normalizado => [código => nº de bienes] */
    private function codigosPorTexto(): array
    {
        $mapa = [];

        $filas = DB::table('siga_patrimonio_ti')
            ->whereNotNull('ubicac_fisica')
            ->select('ubicac_fisica', 'tipo_ubicac', 'cod_ubicac', DB::raw('COUNT(*) AS bienes'))
            ->groupBy('ubicac_fisica', 'tipo_ubicac', 'cod_ubicac')
            ->get();

        foreach ($filas as $f) {
            $codigo = SigaCorrespondenceResolver::codigoUbicacion($f->tipo_ubicac, $f->cod_ubicac);
            if ($codigo === null) {
                continue;
            }

            $texto = SigaCorrespondenceResolver::normalizar($f->ubicac_fisica);
            $mapa[$texto][$codigo] = ($mapa[$texto][$codigo] ?? 0) + (int) $f->bienes;
        }

        return $mapa;
    }
}
