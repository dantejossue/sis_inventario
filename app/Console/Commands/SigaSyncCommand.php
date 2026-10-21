<?php

namespace App\Console\Commands;

use App\Services\Siga\SigaSyncRunner;
use Illuminate\Console\Command;
use Throwable;

class SigaSyncCommand extends Command
{
    protected $signature = 'siga:sync';

    protected $description = 'Concilia con GAPTI los activos TI de la tabla espejo SIGA (siga_patrimonio_ti)';

    public function handle(SigaSyncRunner $runner): int
    {
        $this->info('Iniciando sincronización con SIGA...');

        try {
            $log = $runner->ejecutar();

            $this->table(['Métrica', 'Valor'], [
                ['Filas leídas del espejo SIGA', $log->filas_leidas],
                ['Activos nuevos', $log->activos_nuevos],
                ['Activos actualizados automáticamente', $log->activos_actualizados],
                ['Activos marcados PENDIENTE_ACTUALIZACION (conflicto)', $log->activos_marcados_pendiente],
                ['Valores nuevos sin resolver (siga_pendientes)', $log->valores_pendientes_nuevos],
                ['Filas omitidas por error (ver log)', $log->filas_con_error],
            ]);

            if ($log->valores_pendientes_nuevos > 0) {
                $this->warn("Hay {$log->valores_pendientes_nuevos} valor(es) nuevo(s) sin resolver. Revísalos en GAPTI › Integración SIGA › Pendientes de conciliación (o con: php artisan siga:pendientes).");
            }

            if ($log->activos_marcados_pendiente > 0) {
                $this->warn("{$log->activos_marcados_pendiente} activo(s) quedaron en estado_siga=PENDIENTE_ACTUALIZACION por conflicto entre un movimiento local y un cambio en SIGA. Revisión manual requerida.");
            }

            if ($log->filas_con_error > 0) {
                $this->warn("{$log->filas_con_error} fila(s) de SIGA se omitieron por error; el detalle está en storage/logs.");
            }

            $this->info('Sincronización completada.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('La sincronización falló: ' . $e->getMessage());

            report($e);

            return self::FAILURE;
        }
    }
}
