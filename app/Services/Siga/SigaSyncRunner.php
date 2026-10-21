<?php

namespace App\Services\Siga;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Envoltura de una corrida de siga:sync: candado contra corridas simultáneas
 * (scheduler nocturno vs. botón "Sincronizar ahora") y registro en
 * siga_sync_logs. La usan el comando siga:sync y el botón.
 */
class SigaSyncRunner
{
    private const LOCK = 'siga:sync';

    /** Mayor que cualquier corrida razonable (hoy segundos); si el proceso muere, el candado se libera solo. */
    private const LOCK_SEGUNDOS = 1800;

    /** Pasado este tiempo, un log EN_CURSO se considera abandonado (proceso muerto). */
    private const HORAS_VIGENCIA = 2;

    /** Corrida en curso que aún no se considera abandonada. */
    public static function enCurso(): ?object
    {
        return DB::table('siga_sync_logs')
            ->where('estado', 'EN_CURSO')
            ->where('creado_en', '>=', now()->subHours(self::HORAS_VIGENCIA))
            ->orderByDesc('id_sync_log')
            ->first();
    }

    /**
     * Ejecuta la sincronización y devuelve el log de la corrida ya cerrado.
     * Con $idUsuario queda registrada como MANUAL (botón); sin él, como
     * PROGRAMADO (scheduler o consola).
     *
     * @throws RuntimeException si ya hay otra corrida en curso.
     * @throws Throwable si la sincronización falla (queda registrada como FALLIDO).
     */
    public function ejecutar(?int $idUsuario = null): object
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SEGUNDOS);
        if (! $lock->get()) {
            throw new RuntimeException('Ya hay otra sincronización con SIGA en curso.');
        }

        try {
            $idLog = DB::table('siga_sync_logs')->insertGetId([
                'iniciado_en' => now(),
                'estado' => 'EN_CURSO',
                'origen' => $idUsuario === null ? 'PROGRAMADO' : 'MANUAL',
                'lanzado_por' => $idUsuario,
            ]);

            try {
                // Instancia nueva por corrida: el servicio acumula contadores y caches.
                $resultado = app(SigaSyncService::class)->ejecutar();
            } catch (Throwable $e) {
                $this->cerrar($idLog, 'FALLIDO', ['error' => $e->getMessage()]);
                throw $e;
            }

            $this->cerrar($idLog, 'COMPLETADO', $resultado);

            return DB::table('siga_sync_logs')->where('id_sync_log', $idLog)->first();
        } finally {
            $lock->release();
        }
    }

    private function cerrar(int $idLog, string $estado, array $datos = []): void
    {
        DB::table('siga_sync_logs')->where('id_sync_log', $idLog)->update(
            ['finalizado_en' => now(), 'estado' => $estado] + $datos,
        );
    }
}
