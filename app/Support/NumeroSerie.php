<?php

namespace App\Support;

use App\Models\Activo;
use Illuminate\Support\Collection;

/**
 * Único lugar donde se decide qué es un número de serie válido y cuándo dos
 * series son "la misma" (diagnóstico 2026-11-30, §5).
 *
 * Normalizar: mayúsculas, sin espacios ni guiones ("ABC-123 " = "abc123").
 * No válidas: vacía, S/N, SN, SIN SERIE, -, 0 y S/S (comparadas ya normalizadas).
 */
final class NumeroSerie
{
    /** Series que en realidad dicen "no tiene serie", ya normalizadas ("-" queda vacía). */
    public const NO_VALIDAS = ['', 'S/N', 'SN', 'SINSERIE', '0', 'S/S'];

    /** La misma normalización en SQL, para buscar en activo.numero_serie. */
    private const SQL_NORMALIZADA = "REPLACE(REPLACE(REPLACE(UPPER(TRIM(numero_serie)), ' ', ''), '-', ''), CHAR(9), '')";

    public static function normalizar(?string $serie): string
    {
        return (string) preg_replace('/[\s\-]+/u', '', mb_strtoupper(trim((string) $serie)));
    }

    public static function esValida(?string $serie): bool
    {
        return ! in_array(self::normalizar($serie), self::NO_VALIDAS, true);
    }

    /**
     * Otros activos (incluidos los de baja lógica) con la misma serie
     * normalizada. Vacío si la serie no es válida: "S/S" repetida no avisa.
     *
     * @return Collection<int, Activo> con id_activo, codigo_patrimonial y codigo_interno
     */
    public static function otrosActivosConLaMisma(?string $serie, ?int $excluirIdActivo = null): Collection
    {
        if (! self::esValida($serie)) {
            return collect();
        }

        return Activo::withTrashed()
            ->whereRaw(self::SQL_NORMALIZADA . ' = ?', [self::normalizar($serie)])
            ->when($excluirIdActivo !== null, fn ($q) => $q->where('id_activo', '!=', $excluirIdActivo))
            ->orderBy('codigo_patrimonial')
            ->get(['id_activo', 'codigo_patrimonial', 'codigo_interno']);
    }

    /** Aviso legible si la serie ya la tienen otros activos; null si no. */
    public static function avisoRepetida(?string $serie, ?int $excluirIdActivo = null): ?string
    {
        $otros = self::otrosActivosConLaMisma($serie, $excluirIdActivo);

        if ($otros->isEmpty()) {
            return null;
        }

        $codigos = $otros->take(5)->pluck('codigo_patrimonial')->implode(', ')
            . ($otros->count() > 5 ? ' y ' . ($otros->count() - 5) . ' más' : '');

        return "La serie \"{$serie}\" también la tiene(n) el/los activo(s) con código SBN {$codigos}. "
            . 'Puede ser correcto (kits o combos que comparten serie); si no, revísalo.';
    }
}
