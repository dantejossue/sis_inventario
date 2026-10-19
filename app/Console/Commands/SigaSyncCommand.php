<?php

namespace App\Console\Commands;

use App\Services\Siga\SigaSyncRunner;
use Illuminate\Console\Command;
use Throwable;

class SigaSyncCommand extends Command
{
    protected $signature = 'siga:sync';

    protected $description = 'Sincroniza activos TI desde SIGA (solo lectura) hacia GAPTI y concilia diferencias con el estado actual';

    public function handle(SigaSyncRunner $runner): int
    {
        $this->info('Iniciando sincronización con SIGA...');

        try {
            $resultado = $runner->ejecutar();

            $this->table(['Métrica', 'Valor'], [
                ['Filas leídas de SIGA', $resultado['filas_leidas']],
                ['Activos nuevos', $resultado['activos_nuevos']],
                ['Activos actualizados automáticamente', $resultado['activos_actualizados']],
                ['Activos marcados PENDIENTE_ACTUALIZACION (conflicto)', $resultado['activos_marcados_pendiente']],
                ['Valores nuevos sin resolver (siga_pendientes)', $resultado['valores_pendientes_nuevos']],
                ['Filas omitidas por error (ver log)', $resultado['filas_con_error']],
            ]);

            if ($resultado['valores_pendientes_nuevos'] > 0) {
                $this->warn("Hay {$resultado['valores_pendientes_nuevos']} valor(es) nuevo(s) sin resolver. Revísalos en GAPTI › Integración SIGA › Pendientes de conciliación (o con: php artisan siga:pendientes).");
            }

            if ($resultado['activos_marcados_pendiente'] > 0) {
                $this->warn("{$resultado['activos_marcados_pendiente']} activo(s) quedaron en estado_siga=PENDIENTE_ACTUALIZACION por conflicto entre un movimiento local y un cambio en SIGA. Revisión manual requerida.");
            }

            if ($resultado['filas_con_error'] > 0) {
                $this->warn("{$resultado['filas_con_error']} fila(s) de SIGA se omitieron por error; el detalle está en storage/logs.");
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
