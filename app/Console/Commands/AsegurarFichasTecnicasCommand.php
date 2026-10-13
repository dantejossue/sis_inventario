<?php

namespace App\Console\Commands;

use App\Models\Activo;
use App\Models\ActivoTecnico;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Crea la ficha técnica (activo_tecnico) vacía de los activos cuya categoría
 * efectiva la requiere y aún no la tienen. Usa el mismo camino que siga:sync
 * (Activo::asegurarFichaTecnica), así que es idempotente: nunca toca una ficha
 * existente (manual u OCS) y se puede volver a correr sin duplicar.
 *
 * Sirve también cuando una categoría pasa a requiere_ficha_tecnica = 1.
 */
class AsegurarFichasTecnicasCommand extends Command
{
    protected $signature = 'activos:asegurar-fichas {--dry-run : Solo muestra lo que se crearía}';

    protected $description = 'Crea la ficha técnica faltante de los activos cuya categoría la requiere';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $inicio = now()->startOfSecond();
        $porEstado = [];
        $porCategoria = [];

        // Los dados de baja lógica (soft delete) quedan fuera, igual que en siga:sync.
        $pendientes = Activo::with('categoria', 'modelo.categoriaActivo')
            ->whereDoesntHave('activoTecnico')
            ->orderBy('id_activo');

        $pendientes->chunkById(500, function ($activos) use ($dryRun, &$porEstado, &$porCategoria) {
            DB::transaction(function () use ($activos, $dryRun, &$porEstado, &$porCategoria) {
                foreach ($activos as $activo) {
                    if (! $activo->requiereFichaTecnica()) {
                        continue;
                    }

                    $estado = ActivoTecnico::estadoOperativoPara($activo->situacion_actual);
                    $porEstado[$estado] = ($porEstado[$estado] ?? 0) + 1;
                    $categoria = $activo->categoriaEfectiva()->nombre;
                    $porCategoria[$categoria] = ($porCategoria[$categoria] ?? 0) + 1;

                    if (! $dryRun) {
                        $activo->asegurarFichaTecnica();
                    }
                }
            });
        }, 'id_activo');

        $total = array_sum($porEstado);

        if ($total === 0) {
            $this->info('No hay fichas técnicas faltantes.');

            return self::SUCCESS;
        }

        ksort($porCategoria);
        $this->table(['Categoría', 'Fichas'], collect($porCategoria)->map(fn ($n, $c) => [$c, $n])->values());
        $this->table(['estado_operativo inicial', 'Fichas'], collect($porEstado)->map(fn ($n, $e) => [$e, $n])->values());

        if ($dryRun) {
            $this->warn("Dry-run: se crearían {$total} ficha(s). No se escribió nada.");

            return self::SUCCESS;
        }

        $this->info("Se crearon {$total} ficha(s) técnica(s).");
        $this->line('Reversión (solo fichas creadas ahora y aún sin especificaciones):');
        $this->line($this->sqlReversion($inicio->toDateTimeString()));

        return self::SUCCESS;
    }

    private function sqlReversion(string $desde): string
    {
        $sinDatos = collect(ActivoTecnico::CAMPOS_ESPECIFICACION)
            ->map(fn ($c) => "{$c} IS NULL")
            ->implode(' AND ');

        return "DELETE FROM activo_tecnico WHERE creado_en >= '{$desde}' AND ocs_id IS NULL AND {$sinDatos};";
    }
}
