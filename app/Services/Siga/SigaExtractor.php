<?php

namespace App\Services\Siga;

use Illuminate\Support\Facades\DB;

/**
 * Paso 1 de la integración SIGA -> GAPTI: lee los bienes TI de SIGA (SQL
 * Server, solo lectura) y entrega la copia a SigaEspejo, que la valida y
 * reemplaza la tabla espejo siga_patrimonio_ti de MySQL.
 *
 * Copia los datos tal cual, sin reglas de GAPTI: qué categoría, condición o
 * situación les corresponde se decide en la conciliación (siga:sync). Lo único
 * que se filtra aquí es qué bienes de SIGA son TI. Trae todo lo que SIGA
 * registra del bien y, con SigaNombres, el nombre de cada código, para que el
 * espejo se lea sin ir a SIGA.
 */
class SigaExtractor
{
    public function __construct(private readonly SigaEspejo $espejo) {}

    /*
     * Solo SIG_PATRIMONIO y el catálogo de ítems (lo pide el filtro TI). Los
     * demás nombres los completa SigaNombres leyendo cada catálogo aparte: con
     * todos unidos aquí SQL Server pedía una reserva de memoria que un Express
     * con poca RAM libre no tiene, y la lectura pasaba de ~1 s a varios minutos.
     */
    private const QUERY = <<<'SQL'
        SELECT
            -- Identificación
            p.SEC_EJEC AS sec_ejec,
            p.TIPO_MODALIDAD AS tipo_modalidad,
            p.SECUENCIA AS secuencia,
            p.CODIGO_ACTIVO AS codigo_activo,
            p.CODIGO_BARRA AS codigo_barra,
            p.DESCRIPCION AS descripcion,
            p.NRO_SERIE AS nro_serie,
            p.CARACTERISTICAS AS caracteristicas,
            p.OBSERVACIONES AS observaciones,
            p.OBSERV_FISICO AS observ_fisico,
            p.MEDIDAS AS medidas,
            p.PAIS AS pais,

            -- Catálogo del bien
            p.TIPO_BIEN AS tipo_bien,
            p.GRUPO_BIEN AS grupo_bien,
            p.CLASE_BIEN AS clase_bien,
            p.FAMILIA_BIEN AS familia_bien,
            p.ITEM_BIEN AS item_bien,
            cat.NOMBRE_ITEM AS nombre_item,
            p.TIPO_PATRIM AS tipo_patrim,
            p.CLASE_PATRIM AS clase_patrim,
            p.SUBTIPO AS subtipo,
            p.TIPO_ACTIVO AS tipo_activo,

            -- Marca y modelo
            p.TIPO_MARCA AS tipo_marca,
            p.MARCA AS marca,
            p.MODELO AS modelo,

            -- Estado
            p.ESTADO AS estado,
            p.ESTADO_ACTUAL AS estado_actual,
            p.ESTADO_CONSERV AS estado_conserv,
            p.NRO_MOV_BAJA AS nro_mov_baja,
            -- Antes salía del movimiento de baja (SIG_DET_MOVIM_PATRIMONIO); el
            -- bien guarda el mismo valor (489 de 489 bajas el 2026-12-03).
            CASE WHEN p.NRO_MOV_BAJA IS NOT NULL THEN p.ESTADO_CONSERV_FIN END AS estado_conserv_baja,
            p.ESTADO_CONSERV_FIN AS estado_conserv_fin,
            p.FLAG_UBICA AS flag_ubica,
            p.INVENT_SCANER AS invent_scaner,
            p.FLAG_SALIDA AS flag_salida,

            -- Baja
            p.TIPO_CAUSAL AS tipo_causal,
            p.CLASE_CAUSAL AS clase_causal,
            p.FEC_BAJA_CTBLE AS fec_baja_ctble,
            p.FEC_BAJA_FISICA AS fec_baja_fisica,
            p.OBSERV_BAJA AS observ_baja,
            p.NRO_EXPEDIENTE_BAJA AS nro_expediente_baja,

            -- Adquisición
            p.FECHA_COMPRA AS fecha_compra,
            p.VALOR_COMPRA AS valor_compra,
            p.NRO_PECOSA AS nro_pecosa,
            p.NRO_ORDEN AS nro_orden,
            p.PROVEEDOR AS proveedor,
            p.FECHA_GARANTIA AS fecha_garantia,
            p.FECHA_GARANTIA_FIN AS fecha_garantia_fin,
            p.FLAG_CONTRATO AS flag_contrato,
            p.NRO_CONTRATO AS nro_contrato,
            p.TIPO_MOV_INGR AS tipo_mov_ingr,
            p.TIPO_TRAN_INGR AS tipo_tran_ingr,
            p.NRO_MOV_INGR AS nro_mov_ingr,
            p.TIPO_DOC_REFER AS tipo_doc_refer,
            p.TIPO_DOCUMENTO AS tipo_documento,
            p.NRO_DOCUMENTO AS nro_documento,
            p.FECHA_ALTA AS fecha_alta,
            p.VALOR_NEA AS valor_nea,
            p.FECHA_NEA AS fecha_nea,
            p.ALMACEN AS almacen,
            p.SEC_ALMACEN AS sec_almacen,

            -- Contable
            p.MAYOR AS mayor,
            p.SUB_CTA AS sub_cta,
            p.CLASIFICADOR AS clasificador,
            p.VALOR_INICIAL AS valor_inicial,
            p.ADEPR_ACUMUL AS adepr_acumul,
            p.VIDA_UTIL AS vida_util,
            p.TASA_DEPREC AS tasa_deprec,
            p.FEC_FIN_VIDA AS fec_fin_vida,
            p.ANO_PROCESO AS ano_proceso,
            p.MES_PROCESO AS mes_proceso,

            -- Asignación en SIGA (GAPTI la toma solo como referencia)
            p.EMPLEADO_FINAL AS empleado_final,
            p.TIPO_UBICAC AS tipo_ubicac,
            p.COD_UBICAC AS cod_ubicac,
            p.SEDE AS sede,
            p.pliego AS pliego,
            p.ANO_EJE AS ano_eje,
            p.CENTRO_COSTO AS centro_costo,
            p.EMPLEADO AS empleado,

            -- Trazabilidad en SIGA
            p.FECHA_REG AS fecha_reg,
            p.FECHA_ACT AS fecha_act,
            p.FECHA_MOD AS fecha_mod

        FROM dbo.SIG_PATRIMONIO p
        LEFT JOIN dbo.CATALOGO_BIEN_SERV cat
            ON cat.SEC_EJEC = p.SEC_EJEC AND cat.TIPO_BIEN = p.TIPO_BIEN
           AND cat.GRUPO_BIEN = p.GRUPO_BIEN AND cat.CLASE_BIEN = p.CLASE_BIEN
           AND cat.FAMILIA_BIEN = p.FAMILIA_BIEN AND cat.ITEM_BIEN = p.ITEM_BIEN

        WHERE
            (p.GRUPO_BIEN = '74' AND p.CLASE_BIEN = '08')
         OR (p.GRUPO_BIEN = '95' AND p.CLASE_BIEN = '22' AND p.FAMILIA_BIEN <> '8174')
         OR (p.GRUPO_BIEN = '46' AND p.CLASE_BIEN = '22' AND p.FAMILIA_BIEN IN ('0050','5215','8659','6076','1341'))
         OR (p.GRUPO_BIEN = '74' AND p.CLASE_BIEN = '22' AND (
               cat.NOMBRE_ITEM LIKE '%MULTIFUNCIONAL%'
            OR cat.NOMBRE_ITEM LIKE '%FOTOCOPIADORA%'
            OR cat.NOMBRE_ITEM LIKE '%PANTALLA INTERACTIVA%'
            OR cat.NOMBRE_ITEM LIKE '%PIZARRA DIGITAL%'
            OR cat.NOMBRE_ITEM LIKE '%DUPLICADORA%'
         ))

        -- Sin tope, SQL Server reserva memoria de más para el join; si el
        -- servidor anda corto (p. ej. Express en un equipo con poca RAM libre)
        -- la consulta espera minutos a que se libere antes de correr. Con 1 %
        -- recibe el mínimo que necesita y corre en ~1 s.
        OPTION (MAX_GRANT_PERCENT = 1)
        SQL;

    /**
     * @return array{filas: int, filas_anteriores: int, segundos_lectura: float, segundos_escritura: float, umbral_forzado: bool}
     *
     * @throws SigaEspejoRechazado si la copia no pasa la validación (el espejo no se toca).
     */
    public function ejecutar(bool $forzarUmbral = false): array
    {
        $inicio = microtime(true);
        $filas = $this->leer();
        $segundosLectura = round(microtime(true) - $inicio, 1);

        return ['segundos_lectura' => $segundosLectura]
            + $this->espejo->reemplazar($filas, $forzarUmbral, 'siga:extraer');
    }

    /** @return list<object> filas de SIGA con las columnas del espejo */
    protected function leer(): array
    {
        $consultar = fn (string $sql): array => DB::connection('siga')->select($sql);

        return (new SigaNombres($consultar))->completar($consultar(self::QUERY));
    }
}
