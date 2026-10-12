<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Lista rápida de catálogos de SIGA que siga:sync no pudo resolver. La vía
 * principal para resolverlos es la pantalla Integración SIGA › Pendientes de
 * conciliación (solo ADMINISTRADOR); aquí queda el equivalente por consola.
 *
 * Al resolver se indica el id de la fila destino (marca, modelo, categoría,
 * ubicación, colaborador): el resolver lo usa como alias en las siguientes
 * corridas de siga:sync.
 */
class SigaPendientesCommand extends Command
{
    protected $signature = 'siga:pendientes {--tipo=} {--resolver= : id_pendiente a marcar como RESUELTO} {--destino= : PK de la fila destino (obligatorio con --resolver)}';

    protected $description = 'Lista los valores de SIGA sin resolver contra las tablas de correspondencia';

    public function handle(): int
    {
        if ($idPendiente = $this->option('resolver')) {
            $idDestino = $this->option('destino');

            if (! ctype_digit((string) $idDestino)) {
                $this->error('Indica el id de la fila destino con --destino=<id>.');

                return self::FAILURE;
            }

            $actualizadas = DB::table('siga_pendientes')->where('id_pendiente', $idPendiente)->update([
                'estado' => 'RESUELTO',
                'id_destino_resuelto' => (int) $idDestino,
                'resuelto_en' => now(),
            ]);

            if ($actualizadas === 0) {
                $this->error("No existe el pendiente #{$idPendiente}.");

                return self::FAILURE;
            }

            $this->info("Pendiente #{$idPendiente} marcado como RESUELTO -> destino #{$idDestino}.");

            return self::SUCCESS;
        }

        $query = DB::table('siga_pendientes')->where('estado', 'PENDIENTE');

        if ($tipo = $this->option('tipo')) {
            $query->where('tipo', $tipo);
        }

        $filas = $query->orderByDesc('veces_visto')->get();

        if ($filas->isEmpty()) {
            $this->info('No hay pendientes sin resolver.');

            return self::SUCCESS;
        }

        $this->table(
            ['id', 'tipo', 'valor_origen', 'contexto', 'veces_visto', 'último activo', 'última vez'],
            $filas->map(fn ($f) => [
                $f->id_pendiente, $f->tipo, $f->valor_origen, $f->contexto,
                $f->veces_visto, $f->codigo_siga_activo, $f->ultima_vez_en,
            ])
        );

        $this->line('Para resolver uno: php artisan siga:pendientes --resolver=<id> --destino=<id_tabla_destino>');

        return self::SUCCESS;
    }
}
