<?php

namespace App\Console\Commands;

use App\Services\CargaInicial\CargaInicialPlantilla;
use Illuminate\Console\Command;

class CargaInicialPlantillaCommand extends Command
{
    protected $signature = 'carga-inicial:plantilla
                            {archivo? : Ruta del Excel a generar (por defecto storage/app/carga-inicial/carga-inicial-FECHA.xlsx)}
                            {--sin-ids : Para cargar OTRA base (p. ej. producción vacía): sin ID, enlaces por nombre}';

    protected $description = 'Genera el Excel de carga inicial (sedes, dependencias, ubicaciones, colaboradores) lleno con lo que hay hoy en GAPTI';

    public function handle(CargaInicialPlantilla $plantilla): int
    {
        $archivo = $this->argument('archivo')
            ?? storage_path('app/carga-inicial/carga-inicial-' . now()->format('Y-m-d_His') . '.xlsx');

        $conteo = $plantilla->generar($archivo, sinIds: (bool) $this->option('sin-ids'));

        $this->table(['Hoja', 'Filas'], collect($conteo)->map(fn ($n, $hoja) => [$hoja, $n])->values());
        $this->info("Excel generado: {$archivo}");

        return self::SUCCESS;
    }
}
