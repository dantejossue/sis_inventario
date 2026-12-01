<?php

namespace App\Http\Controllers;

use App\Services\Siga\SigaSyncRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Botón "Sincronizar ahora" de la pantalla de pendientes SIGA: corre la
 * conciliación sobre la tabla espejo en la misma petición (tarda segundos).
 */
class SigaSyncController extends Controller
{
    public function ejecutar(SigaSyncRunner $runner): JsonResponse
    {
        // Margen para una corrida con muchos cambios (p. ej. la primera carga);
        // si el usuario cierra la página, la corrida termina igual.
        set_time_limit(600);
        ignore_user_abort(true);

        try {
            $log = $runner->ejecutar(Auth::id());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'La sincronización falló: ' . $e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Sincronización completada.',
            'sync' => $this->presentar($log),
        ]);
    }

    public function estado(): JsonResponse
    {
        $ultima = DB::table('siga_sync_logs')->orderByDesc('id_sync_log')->first();

        return response()->json([
            'en_curso' => SigaSyncRunner::enCurso() !== null,
            'sync' => $ultima ? $this->presentar($ultima) : null,
        ]);
    }

    private function presentar(object $log): array
    {
        return [
            'id' => $log->id_sync_log,
            'estado' => $log->estado,
            'origen' => $log->origen,
            'iniciado_en' => Carbon::parse($log->iniciado_en)->format('d/m/Y H:i'),
            'duracion_seg' => $log->finalizado_en
                ? (int) Carbon::parse($log->iniciado_en)->diffInSeconds(Carbon::parse($log->finalizado_en))
                : null,
            'filas_leidas' => $log->filas_leidas,
            'activos_nuevos' => $log->activos_nuevos,
            'activos_actualizados' => $log->activos_actualizados,
            'activos_marcados_pendiente' => $log->activos_marcados_pendiente,
            'activos_baja_en_siga' => $log->activos_baja_en_siga ?? 0,
            'activos_no_encontrados' => $log->activos_no_encontrados ?? 0,
            'valores_pendientes_nuevos' => $log->valores_pendientes_nuevos,
            'pendientes_cerrados' => $log->pendientes_cerrados ?? 0,
            'filas_con_error' => $log->filas_con_error,
            'error' => $log->error,
        ];
    }
}
