<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Presenta una fila del espejo SIGA (siga_patrimonio_ti) para leerla: los
 * datos agrupados como en docs/integracion-siga.md §1.1, cada código junto a
 * su nombre ("6 · SEDE FUNDO DON LUIS"), fechas d/m/Y y montos en soles. Solo
 * muestra; no interpreta con reglas de GAPTI (eso lo hace SigaReglas).
 */
final class FichaEspejoSiga
{
    /**
     * @return array<string, list<array{0: string, 1: string}>> grupo => [[etiqueta, valor], ...]
     */
    public static function grupos(object $f): array
    {
        return [
            'Identificación' => [
                ['Código SIGA', self::texto($f->codigo_siga)],
                ['Código patrimonial (SBN)', self::texto($f->codigo_activo)],
                ['Código de barras', self::texto($f->codigo_barra)],
                ['Denominación', self::texto($f->descripcion)],
                ['Serie', self::texto($f->nro_serie)],
                ['Características', self::texto($f->caracteristicas)],
                ['Observaciones', self::texto($f->observaciones)],
                ['Observación física', self::texto($f->observ_fisico)],
            ],
            'Clasificación' => [
                ['Grupo', self::codigo($f->grupo_bien, $f->grupo_nombre)],
                ['Clase', self::codigo($f->clase_bien, $f->clase_nombre)],
                ['Familia', self::codigo($f->familia_bien, $f->familia_nombre)],
                ['Ítem', self::codigo($f->item_bien, $f->nombre_item)],
                ['Tipo de patrimonio', self::codigo(self::unir([$f->tipo_patrim, $f->clase_patrim]), $f->tipo_patrimonio_nombre)],
                ['Subtipo', self::codigo($f->subtipo, $f->subtipo_nombre)],
                ['Tipo de activo', self::texto($f->tipo_activo)],
            ],
            'Marca y modelo' => [
                ['Marca', self::codigo(self::unir([$f->tipo_marca, $f->marca]), $f->marca_nombre)],
                ['Modelo', self::texto($f->modelo)],
            ],
            'Estado' => [
                ['Estado', match ((string) $f->estado) { '1' => 'Vigente', '2' => 'Dado de baja', default => self::texto($f->estado) }],
                ['En uso', self::siNo($f->estado_actual, 'S', 'N')],
                ['Conservación', self::codigo($f->estado_conserv, $f->estado_conserv_nombre)],
                ['Conservación final', self::codigo($f->estado_conserv_fin, $f->estado_conserv_fin_nombre)],
                ['Ubicado en el inventario físico', self::siNo($f->flag_ubica, '1', '0')],
                ['Fuera de la entidad', self::siNo($f->flag_salida, 'S', 'N')],
            ],
            'Baja' => [
                ['Movimiento de baja', self::texto($f->nro_mov_baja)],
                ['Causal', self::codigo(self::unir([$f->tipo_causal, $f->clase_causal]), $f->causal_baja_nombre)],
                ['Conservación al dar de baja', self::texto($f->estado_conserv_baja)],
                ['Fecha de baja física', self::fecha($f->fec_baja_fisica)],
                ['Observación', self::texto($f->observ_baja)],
                ['Expediente', self::texto($f->nro_expediente_baja)],
            ],
            'Adquisición' => [
                ['Forma de ingreso', self::codigo(self::unir([$f->tipo_mov_ingr, $f->tipo_tran_ingr]), $f->forma_ingreso)],
                ['Fecha de alta', self::fecha($f->fecha_alta)],
                ['Fecha de compra', self::fecha($f->fecha_compra)],
                ['Valor de compra', self::soles($f->valor_compra)],
                ['Orden de compra', self::texto($f->nro_orden)],
                ['PECOSA', self::texto($f->nro_pecosa)],
                ['Proveedor', self::codigo($f->proveedor, $f->proveedor_nombre)],
                ['Garantía', self::rango($f->fecha_garantia, $f->fecha_garantia_fin)],
                ['NEA', self::unir([self::fecha($f->fecha_nea, ''), self::soles($f->valor_nea, '')], ' · ') ?: '—'],
            ],
            'Contable' => [
                ['Valor inicial', self::soles($f->valor_inicial)],
                ['Vida útil', $f->vida_util === null ? '—' : rtrim(rtrim(number_format((float) $f->vida_util, 2), '0'), '.') . ' años'],
            ],
            'Asignación en SIGA (referencia)' => [
                ['Ambiente', self::codigo(self::unir([$f->tipo_ubicac, $f->cod_ubicac], '-'), $f->ubicac_fisica)],
                ['Sede', self::codigo($f->sede, $f->sede_nombre)],
                ['Centro de costo', self::codigo($f->centro_costo, $f->centro_costo_nombre) . ($f->ano_eje ? " ({$f->ano_eje})" : '')],
                ['Usuario final', self::codigo($f->empleado_final, $f->empleado_final_nombre)],
                ['Responsable del centro de costo', self::codigo($f->empleado, $f->empleado_nombre)],
            ],
            'Trazabilidad' => [
                ['Última modificación en SIGA', self::fecha($f->fecha_mod, '—', 'd/m/Y H:i')],
                ['Copia extraída el', self::fecha($f->extraido_en, '—', 'd/m/Y H:i')],
            ],
        ];
    }

    /** "6 · SEDE FUNDO DON LUIS"; solo el nombre o solo el código si falta el otro. */
    public static function codigo(mixed $codigo, ?string $nombre): string
    {
        $codigo = trim((string) $codigo);
        $nombre = trim((string) $nombre);

        return match (true) {
            $codigo !== '' && $nombre !== '' => "{$codigo} · {$nombre}",
            $codigo !== '' => $codigo,
            $nombre !== '' => $nombre,
            default => '—',
        };
    }

    public static function texto(mixed $valor): string
    {
        $valor = trim((string) $valor);

        return $valor === '' ? '—' : $valor;
    }

    public static function fecha(mixed $valor, string $vacio = '—', string $formato = 'd/m/Y'): string
    {
        return blank($valor) ? $vacio : Carbon::parse($valor)->format($formato);
    }

    public static function soles(mixed $valor, string $vacio = '—'): string
    {
        return $valor === null || $valor === '' ? $vacio : 'S/ ' . number_format((float) $valor, 2);
    }

    private static function siNo(mixed $valor, string $si, string $no): string
    {
        return match ((string) $valor) { $si => 'Sí', $no => 'No', default => '—' };
    }

    private static function rango(mixed $desde, mixed $hasta): string
    {
        return blank($desde) && blank($hasta) ? '—' : self::fecha($desde) . ' al ' . self::fecha($hasta);
    }

    private static function unir(array $partes, string $separador = '-'): string
    {
        return implode($separador, array_filter(array_map(fn ($p) => trim((string) $p), $partes), fn ($p) => $p !== ''));
    }
}
