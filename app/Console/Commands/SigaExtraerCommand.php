<?php

namespace App\Console\Commands;

use App\Services\Siga\SigaEspejoRechazado;
use App\Services\Siga\SigaEspejoValidador;
use App\Services\Siga\SigaExtractor;
use Illuminate\Console\Command;
use Throwable;

class SigaExtraerCommand extends Command
{
    protected $signature = 'siga:extraer
        {--forzar-umbral : Acepta una copia con menos del ' . SigaEspejoValidador::UMBRAL_PORCENTAJE . ' % de las filas del espejo actual (queda en el log); las demás validaciones siguen}';

    protected $description = 'Copia los bienes TI de SIGA (solo lectura) a la tabla espejo siga_patrimonio_ti, si la copia pasa la validación';

    public function handle(SigaExtractor $extractor): int
    {
        $this->info('Extrayendo bienes TI de SIGA...');

        try {
            $resultado = $extractor->ejecutar((bool) $this->option('forzar-umbral'));
        } catch (SigaEspejoRechazado $e) {
            // Ya quedó en el log y en el aviso de la pantalla de pendientes (SigaEspejo).
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('La extracción falló: ' . $e->getMessage());

            report($e);

            return self::FAILURE;
        }

        $this->table(['Métrica', 'Valor'], [
            ['Filas copiadas a siga_patrimonio_ti', $resultado['filas']],
            ['Filas del espejo anterior', $resultado['filas_anteriores']],
            ['Lectura de SIGA (s)', $resultado['segundos_lectura']],
            ['Escritura en MySQL (s)', $resultado['segundos_escritura']],
        ]);

        if ($resultado['umbral_forzado']) {
            $this->warn('La copia estaba por debajo del umbral y se aceptó por --forzar-umbral (quedó registrado en el log).');
        }

        if ($resultado['familias_nuevas'] === null) {
            $this->warn('No se pudo revisar si hay familias nuevas fuera del filtro TI (detalle en el log).');
        } elseif ($resultado['familias_nuevas']) {
            $this->warn('SIGA tiene familias nuevas fuera del filtro TI; revísalas (también se avisa en Pendientes):');
            foreach ($resultado['familias_nuevas'] as $f) {
                $this->line("  {$f['codigo']}  {$f['ejemplo_item']}  ({$f['bienes']} bienes)");
            }
        }

        $this->info('Extracción completada.');

        return self::SUCCESS;
    }
}
