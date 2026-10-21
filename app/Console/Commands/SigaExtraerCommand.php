<?php

namespace App\Console\Commands;

use App\Services\Siga\SigaExtractor;
use Illuminate\Console\Command;
use Throwable;

class SigaExtraerCommand extends Command
{
    protected $signature = 'siga:extraer';

    protected $description = 'Copia los bienes TI de SIGA (solo lectura) a la tabla espejo siga_patrimonio_ti';

    public function handle(SigaExtractor $extractor): int
    {
        $this->info('Extrayendo bienes TI de SIGA...');

        try {
            $resultado = $extractor->ejecutar();
        } catch (Throwable $e) {
            $this->error('La extracción falló: ' . $e->getMessage());

            report($e);

            return self::FAILURE;
        }

        $this->table(['Métrica', 'Valor'], [
            ['Filas copiadas a siga_patrimonio_ti', $resultado['filas']],
            ['Lectura de SIGA (s)', $resultado['segundos_lectura']],
            ['Escritura en MySQL (s)', $resultado['segundos_escritura']],
        ]);

        $this->info('Extracción completada.');

        return self::SUCCESS;
    }
}
