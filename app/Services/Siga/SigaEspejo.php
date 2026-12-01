<?php

namespace App\Services\Siga;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Escribe la tabla espejo siga_patrimonio_ti a partir de una copia completa
 * de los bienes TI de SIGA. La usa siga:extraer y la usará el endpoint que
 * reciba la copia desde un extractor externo: quien lee SIGA no importa.
 *
 * La copia se valida entera (SigaEspejoValidador) y solo si pasa se reemplaza
 * la tabla, en una transacción: quien la lee ve la copia anterior o la nueva,
 * nunca una a medias. Si se rechaza, el espejo queda como estaba y el rechazo
 * se guarda para avisarlo en la pantalla de pendientes.
 */
class SigaEspejo
{
    public const TABLA = 'siga_patrimonio_ti';

    /** Último rechazo (fecha, origen, resumen); se borra con la siguiente copia aceptada. */
    public const CACHE_ULTIMO_RECHAZO = 'siga:espejo:ultimo_rechazo';

    private const FILAS_POR_INSERT = 500;

    public function __construct(private readonly SigaEspejoValidador $validador) {}

    /**
     * @param  iterable<array|object>  $filas  copia completa, con las columnas del espejo salvo codigo_siga y extraido_en
     * @param  bool  $forzarUmbral  acepta una copia por debajo del umbral de filas (las demás comprobaciones siguen)
     * @param  string  $origen  quién envía la copia (para el log y el aviso)
     * @return array{filas: int, filas_anteriores: int, segundos_escritura: float, umbral_forzado: bool}
     *
     * @throws SigaEspejoRechazado si la copia no pasa la validación.
     */
    public function reemplazar(iterable $filas, bool $forzarUmbral = false, string $origen = 'siga:extraer'): array
    {
        $filas = array_map(fn ($f) => (array) $f, is_array($filas) ? $filas : iterator_to_array($filas, false));
        $anteriores = DB::table(self::TABLA)->count();
        $resultado = $this->validador->validar($filas, $anteriores, $forzarUmbral);

        if ($forzarUmbral) {
            $porcentaje = $anteriores > 0 ? round(count($filas) * 100 / $anteriores, 1) . ' %' : 'sin espejo previo';
            Log::warning("{$origen} --forzar-umbral: copia de " . count($filas) . " filas frente a {$anteriores} del espejo actual ({$porcentaje}); "
                . ($resultado->umbralForzado ? 'el umbral se saltó.' : 'no hacía falta saltar el umbral.'));
        }

        if (! $resultado->valido()) {
            Cache::forever(self::CACHE_ULTIMO_RECHAZO, [
                'fecha' => now()->toDateTimeString(),
                'origen' => $origen,
                'reglas' => $resultado->reglasFallidas(),
                'resumen' => $resultado->resumen(),
            ]);
            Log::error("{$origen}: " . $resultado->resumen());

            throw new SigaEspejoRechazado($resultado);
        }

        $extraidoEn = now();
        $registros = array_map(fn (array $fila): array => $fila + ['extraido_en' => $extraidoEn], $filas);

        $inicio = microtime(true);
        DB::transaction(function () use ($registros): void {
            DB::table(self::TABLA)->delete();

            foreach (array_chunk($registros, self::FILAS_POR_INSERT) as $bloque) {
                DB::table(self::TABLA)->insert($bloque);
            }
        });

        Cache::forget(self::CACHE_ULTIMO_RECHAZO);

        return [
            'filas' => count($registros),
            'filas_anteriores' => $anteriores,
            'segundos_escritura' => round(microtime(true) - $inicio, 1),
            'umbral_forzado' => $resultado->umbralForzado,
        ];
    }
}
