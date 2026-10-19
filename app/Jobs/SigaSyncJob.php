<?php

namespace App\Jobs;

use App\Services\Siga\SigaSyncRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sincronización SIGA lanzada a mano desde la pantalla de pendientes. Corre en
 * la cola porque tarda minutos; el log (siga_sync_logs) ya existe como EN_COLA.
 */
class SigaSyncJob implements ShouldQueue
{
    use Queueable;

    /** Un solo intento: reintentar una sincronización fallida debe ser una decisión del usuario. */
    public int $tries = 1;

    /** Debe ser menor que retry_after de la conexión (config/queue.php). */
    public int $timeout = 1800;

    public function __construct(public int $idLog)
    {
    }

    public function handle(SigaSyncRunner $runner): void
    {
        $runner->ejecutar($this->idLog);
    }

    /** Si el worker mató el job (timeout) sin que el runner cerrara el log, se cierra aquí. */
    public function failed(?Throwable $e): void
    {
        DB::table('siga_sync_logs')
            ->where('id_sync_log', $this->idLog)
            ->whereIn('estado', ['EN_COLA', 'EN_CURSO'])
            ->update([
                'finalizado_en' => now(),
                'estado' => 'FALLIDO',
                'error' => $e?->getMessage() ?? 'El proceso de la cola terminó la sincronización.',
            ]);
    }
}
