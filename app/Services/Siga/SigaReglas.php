<?php

namespace App\Services\Siga;

/**
 * Reglas de GAPTI para interpretar una fila cruda de siga_patrimonio_ti:
 * cómo se traducen su estado de conservación y su situación. La categoría ya
 * no está aquí: se decide por el código de familia en siga_familia_categoria
 * (ver SigaCorrespondenceResolver::resolverCategoria).
 */
final class SigaReglas
{
    /** Código de estado de conservación de SIGA => condicion_actual de GAPTI. */
    public const CONDICION_POR_ESTADO_CONSERV = [
        '1' => 'BUENO',
        '2' => 'REGULAR',
        '3' => 'MALO',
        '4' => 'MALO',
        '5' => 'NUEVO',
        '6' => 'MALO',
        '7' => 'MALO',
    ];

    /** Un bien dado de baja toma el estado de conservación con que se registró la baja, si lo hay. */
    public static function condicion(object $fila): ?string
    {
        $codigo = self::dadoDeBaja($fila) && $fila->estado_conserv_baja !== null
            ? $fila->estado_conserv_baja
            : $fila->estado_conserv;

        return self::CONDICION_POR_ESTADO_CONSERV[$codigo] ?? null;
    }

    public static function situacion(object $fila): string
    {
        if (self::dadoDeBaja($fila)) {
            return 'DADO_DE_BAJA';
        }

        return $fila->estado === '1' && $fila->estado_actual === 'S' ? 'EN_USO' : 'DISPONIBLE';
    }

    private static function dadoDeBaja(object $fila): bool
    {
        return $fila->estado === '2';
    }
}
