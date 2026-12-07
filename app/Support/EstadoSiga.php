<?php

namespace App\Support;

use App\Models\Activo;
use App\Models\CategoriaActivo;
use App\Models\Colaborador;
use App\Models\Marca;
use App\Models\Modelo;
use App\Models\Ubicacion;
use App\Services\Siga\SigaSyncService;
use Carbon\Carbon;

/**
 * Explica el Estado SIGA de un activo: por qué está en "Datos incompletos",
 * en conflicto, de baja en SIGA o no encontrado. El estado lo calcula
 * siga:sync; aquí solo se traduce a algo que se pueda leer y resolver.
 */
final class EstadoSiga
{
    /** Color del badge por estado (clases bg-label-*). */
    public const COLORES = [
        'NO_APLICA'               => 'secondary',
        'REGISTRADO'              => 'success',
        'OBSERVADO'               => 'danger',
        'PENDIENTE_ACTUALIZACION' => 'warning',
        'BAJA_EN_SIGA'            => 'danger',
        'NO_ENCONTRADO_EN_SIGA'   => 'warning',
    ];

    /** Campo de catálogo => etiqueta, para el aviso de cambios del SIGA (H1). */
    private const CAMPOS_CATALOGO = [
        'id_categoria' => 'Categoría',
        'id_marca'     => 'Marca',
        'id_modelo'    => 'Modelo',
    ];

    /** Campo de GAPTI => etiqueta, para las diferencias de un conflicto. */
    private const CAMPOS = [
        'id_ubicacion_actual'   => 'Ubicación',
        'id_responsable_actual' => 'Responsable',
        'condicion_actual'      => 'Condición',
        'situacion_actual'      => 'Situación',
    ];

    public static function etiqueta(?string $estado): string
    {
        return Activo::ESTADO_SIGA_LABELS[$estado] ?? (string) $estado;
    }

    /** Estados que piden hacer algo (los que no son Registrado ni No aplica). */
    public static function requiereAtencion(?string $estado): bool
    {
        return ! in_array($estado, ['REGISTRADO', 'NO_APLICA', null], true);
    }

    /**
     * Motivo en una frase, o null si el estado no pide nada. El snapshot de
     * SIGA (fila de siga_asset_snapshots) solo afina el conflicto y el "no
     * encontrado"; sin él se da el motivo general.
     */
    public static function motivo(Activo $activo, ?object $snapshot = null): ?string
    {
        return match ($activo->estado_siga) {
            'OBSERVADO' => self::motivoIncompleto($activo),
            'PENDIENTE_ACTUALIZACION' => ($campos = array_column($snapshot ? self::diferencias($activo, $snapshot) : [], 'campo'))
                ? 'GAPTI y SIGA cambiaron de forma distinta: ' . mb_strtolower(implode(', ', $campos)) . '. Revisa cuál es el correcto.'
                : 'GAPTI y SIGA cambiaron el mismo dato de forma distinta. Revisa cuál es el correcto.',
            'BAJA_EN_SIGA' => 'SIGA lo dio de baja y en GAPTI sigue vigente: registra la baja en Bajas de Equipos.',
            'NO_ENCONTRADO_EN_SIGA' => 'Ya no aparece en la copia de SIGA'
                . ($snapshot?->sincronizado_en ? ' (visto por última vez el ' . Carbon::parse($snapshot->sincronizado_en)->format('d/m/Y') . ')' : '')
                . '. No se dio de baja: revisa si se anuló o reclasificó en SIGA.',
            default => null,
        };
    }

    private static function motivoIncompleto(Activo $activo): string
    {
        $faltan = array_keys(array_filter([
            'categoría' => $activo->id_categoria === null,
            'marca'     => $activo->id_marca === null,
        ]));

        return $faltan === []
            ? 'Falta completar el catálogo; se recalcula en la próxima sincronización.'
            : 'Falta: ' . implode(' y ', $faltan) . ' (SIGA no la informa o no se pudo asociar). Complétala al editar el activo.';
    }

    /**
     * Campos en que GAPTI difiere de lo último que dijo SIGA, con valores legibles.
     *
     * @return list<array{campo: string, gapti: string, siga: string}>
     */
    public static function diferencias(Activo $activo, object $snapshot): array
    {
        $diferencias = [];

        foreach (SigaSyncService::CAMPOS_CONCILIADOS as $campoGapti => $campoSiga) {
            $gapti = $activo->{$campoGapti};
            $siga = $snapshot->{$campoSiga} ?? null;

            if ($siga === null || $gapti == $siga) {
                continue;
            }

            $diferencias[] = [
                'clave' => $campoGapti,
                'campo' => self::CAMPOS[$campoGapti],
                'gapti' => self::legible($campoGapti, $gapti),
                'siga'  => self::legible($campoGapti, $siga),
            ];
        }

        return $diferencias;
    }

    /**
     * H1: categoría, marca o modelo que SIGA cambió en un bien ya registrado y
     * que no coinciden con GAPTI (snapshot.aviso_catalogo). Solo informativo.
     *
     * @return list<array{clave: string, campo: string, gapti: string, siga: string}>
     */
    public static function diferenciasCatalogo(Activo $activo, ?object $snapshot): array
    {
        $avisados = json_decode($snapshot->aviso_catalogo ?? 'null', true) ?? [];
        $diferencias = [];

        foreach (SigaSyncService::CAMPOS_CATALOGO as $campoGapti => $campoSiga) {
            if (! in_array($campoGapti, $avisados, true)) {
                continue;
            }

            $diferencias[] = [
                'clave' => $campoGapti,
                'campo' => self::CAMPOS_CATALOGO[$campoGapti],
                'gapti' => self::legible($campoGapti, $activo->{$campoGapti}),
                'siga'  => self::legible($campoGapti, $snapshot->{$campoSiga}),
            ];
        }

        return $diferencias;
    }

    private static function legible(string $campo, mixed $valor): string
    {
        if ($valor === null) {
            return '—';
        }

        return match ($campo) {
            'id_ubicacion_actual'   => Ubicacion::whereKey($valor)->value('nombre') ?? "#{$valor}",
            'id_responsable_actual' => Colaborador::find($valor)?->nombre_completo ?? "#{$valor}",
            'condicion_actual'      => Activo::CONDICION_LABELS[$valor] ?? (string) $valor,
            'situacion_actual'      => Activo::SITUACION_LABELS[$valor] ?? (string) $valor,
            'id_categoria'          => CategoriaActivo::whereKey($valor)->value('nombre') ?? "#{$valor}",
            'id_marca'              => Marca::whereKey($valor)->value('nombre') ?? "#{$valor}",
            'id_modelo'             => Modelo::whereKey($valor)->value('nombre') ?? "#{$valor}",
            default                 => (string) $valor,
        };
    }
}
