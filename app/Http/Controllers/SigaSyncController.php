<?php

namespace App\Http\Controllers;

use App\Services\Siga\SigaSyncRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Botón "Sincronizar ahora" de la pantalla de pendientes SIGA: encola la
 * sincronización y expone su estado para que la página lo consulte.
 */
class SigaSyncController extends Controller
{
    public function ejecutar(SigaSyncRunner $runner): JsonResponse
    {
        if (SigaSyncRunner::enCurso()) {
            return response()->json(['message' => 'Ya hay una sincronización con SIGA en cola o en curso.'], 409);
        }

        $idLog = $runner->encolar(Auth::id());

        return response()->json([
            'message' => 'Sincronización encolada.',
            'sync' => $this->presentar(DB::table('siga_sync_logs')->where('id_sync_log', $idLog)->first()),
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
            'valores_pendientes_nuevos' => $log->valores_pendientes_nuevos,
            'filas_con_error' => $log->filas_con_error,
            'error' => $log->error,
        ];
    }
}
