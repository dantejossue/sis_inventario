<?php

namespace App\Services\Siga;

use App\Jobs\SigaSyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Envoltura de una corrida de siga:sync: candado contra corridas simultáneas
 * (scheduler nocturno vs. botón "Sincronizar ahora") y registro en
 * siga_sync_logs. La usan el comando siga:sync y el SigaSyncJob.
 */
class SigaSyncRunner
{
    private const LOCK = 'siga:sync';

    /** Mayor que cualquier corrida razonable (hoy ~134 s); si el proceso muere, el candado se libera solo. */
    private const LOCK_SEGUNDOS = 7200;

    /** Pasado este tiempo, un log EN_COLA/EN_CURSO se considera abandonado (worker caído o proceso muerto). */
    private const HORAS_VIGENCIA = 2;

    /** Última corrida encolada o en curso que aún no se considera abandonada. */
    public static function enCurso(): ?object
    {
        return DB::table('siga_sync_logs')
            ->whereIn('estado', ['EN_COLA', 'EN_CURSO'])
            ->where('creado_en', '>=', now()->subHours(self::HORAS_VIGENCIA))
            ->orderByDesc('id_sync_log')
            ->first();
    }

    /** Registra la corrida como EN_COLA y la despacha al worker. Devuelve el id del log. */
    public function encolar(int $idUsuario): int
    {
        $idLog = DB::table('siga_sync_logs')->insertGetId([
            'iniciado_en' => now(),
            'estado' => 'EN_COLA',
            'origen' => 'MANUAL',
            'lanzado_por' => $idUsuario,
        ]);

        SigaSyncJob::dispatch($idLog);

        return $idLog;
    }

    /**
     * Ejecuta la sincronización y devuelve las métricas del servicio. Con
     * $idLog continúa un log ya creado (corrida encolada); sin él crea uno
     * nuevo (corrida programada o por consola).
     *
     * @throws RuntimeException si ya hay otra corrida en curso.
     * @throws Throwable si la sincronización falla (queda registrada como FALLIDO).
     */
    public function ejecutar(?int $idLog = null): array
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SEGUNDOS);
        if (! $lock->get()) {
            $mensaje = 'Ya hay otra sincronización con SIGA en curso.';
            if ($idLog !== null) {
                $this->cerrar($idLog, 'FALLIDO', ['error' => $mensaje]);
            }
            throw new RuntimeException($mensaje);
        }

        try {
            if ($idLog === null) {
                $idLog = DB::table('siga_sync_logs')->insertGetId([
                    'iniciado_en' => now(),
                    'estado' => 'EN_CURSO',
                    'origen' => 'PROGRAMADO',
                ]);
            } else {
                DB::table('siga_sync_logs')->where('id_sync_log', $idLog)->update([
                    'iniciado_en' => now(),
                    'estado' => 'EN_CURSO',
                ]);
            }

            try {
                // Instancia nueva por corrida: el servicio acumula contadores y caches.
                $resultado = app(SigaSyncService::class)->ejecutar();
            } catch (Throwable $e) {
                $this->cerrar($idLog, 'FALLIDO', ['error' => $e->getMessage()]);
                throw $e;
            }

            $this->cerrar($idLog, 'COMPLETADO', $resultado);

            return $resultado;
        } finally {
            $lock->release();
        }
    }

    public function cerrar(int $idLog, string $estado, array $datos = []): void
    {
        DB::table('siga_sync_logs')->where('id_sync_log', $idLog)->update(
            ['finalizado_en' => now(), 'estado' => $estado] + $datos,
        );
    }
}
