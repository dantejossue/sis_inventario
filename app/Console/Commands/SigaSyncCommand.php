<?php

namespace App\Console\Commands;

use App\Services\Siga\SigaSyncRunner;
use Illuminate\Console\Command;
use Throwable;

class SigaSyncCommand extends Command
{
    protected $signature = 'siga:sync
        {--extraer : Antes de conciliar, actualiza la tabla espejo con siga:extraer; si la extracción falla, no concilia}';

    protected $description = 'Concilia con GAPTI los activos TI de la tabla espejo SIGA (siga_patrimonio_ti)';

    public function handle(SigaSyncRunner $runner): int
    {
        // Conciliar una copia que no se pudo actualizar no trae nada nuevo y
        // oculta el fallo: mejor detenerse y que el error llegue a la alerta.
        if ($this->option('extraer') && $this->call('siga:extraer') !== self::SUCCESS) {
            $this->error('No se concilió porque la extracción de SIGA falló.');

            return self::FAILURE;
        }

        $this->info('Iniciando sincronización con SIGA...');

        try {
            $log = $runner->ejecutar();

            $this->table(['Métrica', 'Valor'], [
                ['Filas leídas del espejo SIGA', $log->filas_leidas],
                ['Activos nuevos', $log->activos_nuevos],
                ['Activos actualizados automáticamente', $log->activos_actualizados],
                ['Activos marcados PENDIENTE_ACTUALIZACION (conflicto)', $log->activos_marcados_pendiente],
                ['Activos dados de baja en SIGA sin registrar en GAPTI (BAJA_EN_SIGA)', $log->activos_baja_en_siga ?? 0],
                ['Activos que ya no están en SIGA (NO_ENCONTRADO_EN_SIGA)', $log->activos_no_encontrados ?? 0],
                ['Valores nuevos sin resolver (siga_pendientes)', $log->valores_pendientes_nuevos],
                ['Pendientes cerrados (ya no aparecen)', $log->pendientes_cerrados ?? 0],
                ['Filas omitidas por error (ver log)', $log->filas_con_error],
            ]);

            if ($log->valores_pendientes_nuevos > 0) {
                $this->warn("Hay {$log->valores_pendientes_nuevos} valor(es) nuevo(s) sin resolver. Revísalos en GAPTI › Integración SIGA › Pendientes de conciliación (o con: php artisan siga:pendientes).");
            }

            if ($log->activos_marcados_pendiente > 0) {
                $this->warn("{$log->activos_marcados_pendiente} activo(s) quedaron en estado_siga=PENDIENTE_ACTUALIZACION por conflicto entre un movimiento local y un cambio en SIGA. Revisión manual requerida.");
            }

            if (($log->activos_baja_en_siga ?? 0) > 0) {
                $this->warn("{$log->activos_baja_en_siga} activo(s) están de baja en SIGA pero vigentes en GAPTI (estado_siga=BAJA_EN_SIGA). Registra la baja en Bajas de Equipos.");
            }

            if (($log->activos_no_encontrados ?? 0) > 0) {
                $this->warn("{$log->activos_no_encontrados} activo(s) ya no están en la copia de SIGA (estado_siga=NO_ENCONTRADO_EN_SIGA). No se dieron de baja: revísalos.");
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
