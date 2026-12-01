<?php

namespace App\Services\Siga;

use Illuminate\Support\Facades\Schema;

/**
 * Valida una copia completa de los bienes TI de SIGA antes de que reemplace
 * la tabla espejo siga_patrimonio_ti. No sabe de dónde vienen las filas (la
 * consulta de siga:extraer o, más adelante, un extractor externo): solo
 * revisa su forma y su contenido.
 *
 * Si falla cualquier comprobación, la copia entera se rechaza (diagnóstico
 * 2026-11-30, §6): descartar solo las filas malas haría que esos bienes
 * aparecieran como NO_ENCONTRADO_EN_SIGA.
 */
class SigaEspejoValidador
{
    /** Columnas que no pueden venir vacías. */
    public const COLUMNAS_OBLIGATORIAS = ['sec_ejec', 'tipo_modalidad', 'secuencia', 'codigo_activo', 'estado'];

    /** La copia nueva debe traer al menos este porcentaje de las filas del espejo actual. */
    public const UMBRAL_PORCENTAJE = 95;

    /** Ejemplos que se muestran por cada problema. */
    public const EJEMPLOS = 5;

    /** Columnas que no vienen en la copia: una la calcula MySQL y la otra la pone quien escribe. */
    private const COLUMNAS_NO_ENVIADAS = ['codigo_siga', 'extraido_en'];

    /**
     * @param  iterable<array|object>  $filas
     * @param  int  $filasAnteriores  filas del espejo que se va a reemplazar (0 = no hay umbral)
     */
    public function validar(iterable $filas, int $filasAnteriores, bool $forzarUmbral = false): SigaEspejoResultado
    {
        $filas = array_map(fn ($f) => (array) $f, is_array($filas) ? $filas : iterator_to_array($filas, false));
        $total = count($filas);
        $errores = [];

        if ($total === 0) {
            $errores[] = $this->error('vacia', 'La copia de SIGA no trae ninguna fila (casi seguro un error de conexión o de base de datos).', 0, []);

            return new SigaEspejoResultado($errores, $total, $filasAnteriores, false);
        }

        $esperadas = $this->columnasEsperadas();
        $incompletas = [];
        $sobrantes = [];
        $nulas = [];
        $sbnInvalidos = [];
        $vistos = [];
        $repetidos = [];

        foreach ($filas as $i => $fila) {
            $id = $this->identificar($fila, $i);
            $columnas = array_keys($fila);

            if ($faltan = array_diff($esperadas, $columnas)) {
                $incompletas[] = "{$id}: faltan " . implode(', ', $faltan);
            }
            if ($sobran = array_diff($columnas, $esperadas)) {
                $sobrantes[] = "{$id}: sobran " . implode(', ', $sobran);
            }

            foreach (self::COLUMNAS_OBLIGATORIAS as $columna) {
                if (! isset($fila[$columna]) || trim((string) $fila[$columna]) === '') {
                    $nulas[] = "{$id}: {$columna} vacío";
                }
            }

            $sbn = isset($fila['codigo_activo']) ? trim((string) $fila['codigo_activo']) : '';
            if ($sbn !== '' && preg_match('/^\d{12}$/', $sbn) !== 1) {
                $sbnInvalidos[] = "{$id}: código SBN \"{$sbn}\"";
            }

            if (isset($fila['sec_ejec'], $fila['tipo_modalidad'], $fila['secuencia'])) {
                $clave = (int) $fila['sec_ejec'] . '-' . (int) $fila['tipo_modalidad'] . '-' . (int) $fila['secuencia'];
                if (isset($vistos[$clave])) {
                    $repetidos[$clave] = $clave;
                }
                $vistos[$clave] = true;
            }
        }

        if ($incompletas !== []) {
            $errores[] = $this->error('columnas_faltantes', 'Filas sin todas las columnas del espejo.', count($incompletas), $incompletas);
        }
        if ($sobrantes !== []) {
            $errores[] = $this->error('columnas_sobrantes', 'Filas con columnas que el espejo no tiene.', count($sobrantes), $sobrantes);
        }
        if ($nulas !== []) {
            $errores[] = $this->error('obligatorias_vacias', 'Columnas obligatorias vacías (' . implode(', ', self::COLUMNAS_OBLIGATORIAS) . ').', count($nulas), $nulas);
        }
        if ($sbnInvalidos !== []) {
            $errores[] = $this->error('sbn_invalido', 'Códigos SBN (codigo_activo) que no tienen 12 dígitos.', count($sbnInvalidos), $sbnInvalidos);
        }
        if ($repetidos !== []) {
            $errores[] = $this->error('codigo_siga_repetido', 'codigo_siga (SEC_EJEC-TIPO_MODALIDAD-SECUENCIA) repetido.', count($repetidos), array_values($repetidos));
        }

        $bajoUmbral = $filasAnteriores > 0 && $total * 100 < $filasAnteriores * self::UMBRAL_PORCENTAJE;
        if ($bajoUmbral && ! $forzarUmbral) {
            $porcentaje = round($total * 100 / $filasAnteriores, 1);
            $errores[] = $this->error(
                'umbral',
                "La copia trae {$total} filas, el {$porcentaje} % de las {$filasAnteriores} del espejo actual (mínimo " . self::UMBRAL_PORCENTAJE . ' %). Si la caída es real, usa siga:extraer --forzar-umbral.',
                $filasAnteriores - $total,
                [],
            );
        }

        return new SigaEspejoResultado($errores, $total, $filasAnteriores, $bajoUmbral && $forzarUmbral);
    }

    /** @return list<string> */
    public function columnasEsperadas(): array
    {
        return array_values(array_diff(Schema::getColumnListing('siga_patrimonio_ti'), self::COLUMNAS_NO_ENVIADAS));
    }

    private function identificar(array $fila, int $indice): string
    {
        return isset($fila['sec_ejec'], $fila['tipo_modalidad'], $fila['secuencia'])
            ? "{$fila['sec_ejec']}-{$fila['tipo_modalidad']}-{$fila['secuencia']}"
            : 'fila ' . ($indice + 1);
    }

    private function error(string $regla, string $mensaje, int $cantidad, array $casos): array
    {
        return [
            'regla' => $regla,
            'mensaje' => $mensaje,
            'cantidad' => $cantidad,
            'ejemplos' => array_slice($casos, 0, self::EJEMPLOS),
        ];
    }
}
