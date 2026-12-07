<?php

namespace App\Console\Commands;

use App\Services\Ocs\OcsSincronizador;
use Illuminate\Console\Command;
use Throwable;

/**
 * Trae de OCS Inventory los equipos con inventario nuevo, los vincula con sus
 * activos y actualiza la ficha técnica. Ver App\Services\Ocs\OcsSincronizador.
 */
class OcsSyncCommand extends Command
{
    protected $signature = 'ocs:sync
        {--completa : Revisa todos los equipos de OCS, no solo los que cambiaron}
        {--equipo= : Solo este equipo (ID de OCS)}';

    protected $description = 'Sincroniza la ficha técnica de los activos con OCS Inventory';

    public function handle(): int
    {
        try {
            $sync = app(OcsSincronizador::class);
            $this->info('Fuente: ' . $sync->fuente()->nombre());

            if ($id = $this->option('equipo')) {
                $equipo = $sync->sincronizarEquipo((int) $id);
                $this->line($equipo ? "Equipo {$equipo->nombre}: {$equipo->estado}" . ($equipo->motivo ? " — {$equipo->motivo}" : '') : 'No existe en OCS.');

                return self::SUCCESS;
            }

            $r = $sync->ejecutar(null, (bool) $this->option('completa'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Revisados', 'Vinculados', 'Fichas actualizadas', 'Serie distinta', 'Sin vincular', 'Errores'], [[
            $r->total_detectados, $r->total_vinculados, $r->total_actualizados,
            $r->total_con_diferencias, $r->total_sin_vincular, $r->total_errores,
        ]]);
        if ($r->observaciones) {
            $this->warn($r->observaciones);
        }

        return $r->estado === 'ERROR' ? self::FAILURE : self::SUCCESS;
    }
}
