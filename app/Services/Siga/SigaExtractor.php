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
 * que se filtra aquí es qué bienes de SIGA son TI. La validación (copia no
 * vacía, columnas, SBN, duplicados, umbral) vive en SigaEspejoValidador para
 * que la reutilice un extractor externo.
 */
class SigaExtractor
{
    public function __construct(private readonly SigaEspejo $espejo) {}

    private const QUERY = <<<'SQL'
        SELECT
            p.SEC_EJEC AS sec_ejec,
            p.TIPO_MODALIDAD AS tipo_modalidad,
            p.SECUENCIA AS secuencia,
            p.CODIGO_ACTIVO AS codigo_activo,
            p.NRO_SERIE AS nro_serie,
            p.CARACTERISTICAS AS caracteristicas,
            p.OBSERVACIONES AS observaciones,
            p.OBSERV_FISICO AS observ_fisico,

            p.GRUPO_BIEN AS grupo_bien,
            p.CLASE_BIEN AS clase_bien,
            p.FAMILIA_BIEN AS familia_bien,
            p.ITEM_BIEN AS item_bien,
            cat.NOMBRE_ITEM AS nombre_item,

            p.TIPO_MARCA AS tipo_marca,
            p.MARCA AS marca,
            mca.NOMBRE AS marca_nombre,
            p.MODELO AS modelo,

            p.ESTADO AS estado,
            p.ESTADO_ACTUAL AS estado_actual,
            p.ESTADO_CONSERV AS estado_conserv,
            p.NRO_MOV_BAJA AS nro_mov_baja,
            d.ESTADO_CONSERV_FIN AS estado_conserv_baja,

            p.FECHA_COMPRA AS fecha_compra,
            p.VALOR_COMPRA AS valor_compra,
            p.NRO_PECOSA AS nro_pecosa,
            p.NRO_ORDEN AS nro_orden,
            p.PROVEEDOR AS proveedor,
            prov.NOMBRE_PROV AS proveedor_nombre,
            p.FECHA_GARANTIA AS fecha_garantia,
            p.FECHA_GARANTIA_FIN AS fecha_garantia_fin,

            p.EMPLEADO_FINAL AS empleado_final,
            p.TIPO_UBICAC AS tipo_ubicac,
            p.COD_UBICAC AS cod_ubicac,
            ubi.UBICAC_FISICA AS ubicac_fisica,
            p.SEDE AS sede,
            p.pliego AS pliego,
            p.ANO_EJE AS ano_eje,
            p.CENTRO_COSTO AS centro_costo,
            cc.NOMBRE_DEPEND AS centro_costo_nombre

        FROM dbo.SIG_PATRIMONIO p
        LEFT JOIN dbo.CATALOGO_BIEN_SERV cat
            ON cat.SEC_EJEC = p.SEC_EJEC AND cat.TIPO_BIEN = p.TIPO_BIEN
           AND cat.GRUPO_BIEN = p.GRUPO_BIEN AND cat.CLASE_BIEN = p.CLASE_BIEN
           AND cat.FAMILIA_BIEN = p.FAMILIA_BIEN AND cat.ITEM_BIEN = p.ITEM_BIEN
        LEFT JOIN dbo.MARCA mca ON mca.TIPO_MARCA = p.TIPO_MARCA AND mca.MARCA = p.MARCA
        LEFT JOIN dbo.SIG_CONTRATISTAS prov ON prov.PROVEEDOR = p.PROVEEDOR
        LEFT JOIN dbo.SIG_UBICAC_FISICA ubi ON ubi.TIPO_UBICAC = p.TIPO_UBICAC AND ubi.COD_UBICAC = p.COD_UBICAC
        LEFT JOIN dbo.SIG_CENTRO_COSTO cc ON cc.ANO_EJE = p.ANO_EJE AND cc.SEC_EJEC = p.SEC_EJEC AND cc.CENTRO_COSTO = p.CENTRO_COSTO
        LEFT JOIN dbo.SIG_DET_MOVIM_PATRIMONIO d
            ON d.SEC_EJEC = p.SEC_EJEC AND d.TIPO_MODALIDAD = p.TIPO_MODALIDAD
           AND d.SECUENCIA = p.SECUENCIA AND d.NRO_MOV_BAJA = p.NRO_MOV_BAJA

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

        -- Sin tope, SQL Server reserva ~12 MB de memoria para los joins; si el
        -- servidor anda corto (p. ej. Express en un equipo con poca RAM libre)
        -- la consulta espera ~6 min a que se libere antes de correr. Con 1 %
        -- recibe el mínimo que necesita (~4 MB) y corre en ~1 s.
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
        return DB::connection('siga')->select(self::QUERY);
    }
}
