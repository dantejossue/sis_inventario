<?php

namespace App\Console\Commands;

use App\Services\CargaInicial\CargaInicialImportador;
use Illuminate\Console\Command;

class CargaInicialImportarCommand extends Command
{
    protected $signature = 'carga-inicial:importar
                            {archivo : Excel generado con carga-inicial:plantilla y corregido}
                            {--dry-run : Valida y muestra el reporte sin guardar nada}
                            {--ignorar-origen : Acepta un Excel generado en otra base (solo si esta es una copia exacta de aquella)}';

    protected $description = 'Carga el Excel de carga inicial: crea o actualiza sedes, dependencias, ubicaciones y colaboradores (nunca borra)';

    public function handle(CargaInicialImportador $importador): int
    {
        $prueba = (bool) $this->option('dry-run');
        $resultado = $importador->importar($this->argument('archivo'), $prueba, (bool) $this->option('ignorar-origen'));

        $this->table(
            ['Hoja', 'Nuevos', 'Actualizados', 'Sin cambios', 'Unidas'],
            collect($resultado['conteo'])->map(fn ($c, $hoja) => [$hoja, $c['creados'], $c['actualizados'], $c['sin_cambios'], $c['unidos']])->values(),
        );

        if ($resultado['avisos'] !== []) {
            $this->warn('Avisos (' . count($resultado['avisos']) . '):');
            $this->table(['Hoja', 'Fila', 'Aviso'], $this->filas($resultado['avisos']));
        }

        if ($resultado['errores'] !== []) {
            $this->error('Errores (' . count($resultado['errores']) . '): no se guardó nada. Corrige el Excel y vuelve a probar.');
            $this->table(['Hoja', 'Fila', 'Error'], $this->filas($resultado['errores']));

            return self::FAILURE;
        }

        $prueba
            ? $this->info('Prueba sin errores: no se guardó nada. Para cargar, repite sin --dry-run.')
            : $this->info('Carga completada.');

        return self::SUCCESS;
    }

    private function filas(array $lista): array
    {
        return array_map(fn ($e) => [$e['hoja'], $e['fila'] ?: '—', $e['mensaje']], $lista);
    }
}
