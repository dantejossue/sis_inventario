<?php

namespace App\Services\Siga;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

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
    /**
     * Qué bienes de SIGA son TI. Lo usan la copia (QUERY) y la revisión de
     * familias que se quedan fuera (QUERY_FAMILIAS_FUERA).
     */
    private const FILTRO_TI = <<<'SQL'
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
        SQL;

    /**
     * Familias de 46-22 y 74-22 que se revisaron (2026-12-07, copia local de
     * SIGA) y no son TI: no se copian ni se avisan. Una familia que aparezca
     * fuera del filtro y no esté aquí se avisa en Pendientes para revisarla:
     * si es TI, se agrega a FILTRO_TI; si no, aquí.
     */
    public const FAMILIAS_FUERA_REVISADAS = [
        '46-22-1772', // Cautín eléctrico
        '46-22-3278', // Controlador lógico programable (PLC)
        '46-22-4785', // Iluminación de emergencia
        '46-22-4838', // Luces portátiles LED
        '46-22-6507', // Grupo electrógeno
        '46-22-6829', // Lámpara de espectro completo
        '46-22-8228', // Reflector LED
        '46-22-9089', // Tablero de control eléctrico
        '46-22-9304', // Tablero de transferencia automática
        '74-22-0001', // Cámara multiespectral
        '74-22-0853', // Cámara fotográfica profesional
        '74-22-0897', // Cámara mirrorless
        '74-22-0942', // Contador de billetes
        '74-22-1655', // Destructora de documentos
        '74-22-1789', // Detector de billetes falsos
        '74-22-1923', // Detector de metales tipo arco
        '74-22-2191', // Detector manual de metales
        '74-22-2993', // Guillotina
        '74-22-3261', // Anilladora perforadora
        '74-22-4599', // Espiraladora
        '74-22-8880', // Reloj de mesa digital
        '74-22-9147', // Reloj de pared
        '74-22-9415', // Reloj marcador biométrico
        '74-22-9989', // Surtidor de agua
    ];

    /** Familias fuera del filtro que no están revisadas: las muestra Pendientes. */
    public const CACHE_FAMILIAS_NUEVAS = 'siga:extractor:familias_fuera_nuevas';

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
            p.FLAG_SALIDA AS flag_salida,

            -- Baja
            p.TIPO_CAUSAL AS tipo_causal,
            p.CLASE_CAUSAL AS clase_causal,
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
            p.TIPO_MOV_INGR AS tipo_mov_ingr,
            p.TIPO_TRAN_INGR AS tipo_tran_ingr,
            p.FECHA_ALTA AS fecha_alta,
            p.VALOR_NEA AS valor_nea,
            p.FECHA_NEA AS fecha_nea,

            -- Contable (solo lo que usa GAPTI)
            p.VALOR_INICIAL AS valor_inicial,
            p.VIDA_UTIL AS vida_util,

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
            p.FECHA_MOD AS fecha_mod

        FROM dbo.SIG_PATRIMONIO p
        LEFT JOIN dbo.CATALOGO_BIEN_SERV cat
            ON cat.SEC_EJEC = p.SEC_EJEC AND cat.TIPO_BIEN = p.TIPO_BIEN
           AND cat.GRUPO_BIEN = p.GRUPO_BIEN AND cat.CLASE_BIEN = p.CLASE_BIEN
           AND cat.FAMILIA_BIEN = p.FAMILIA_BIEN AND cat.ITEM_BIEN = p.ITEM_BIEN

        WHERE
        SQL . self::FILTRO_TI . <<<'SQL'

        -- Sin tope, SQL Server reserva memoria de más para el join; si el
        -- servidor anda corto (p. ej. Express en un equipo con poca RAM libre)
        -- la consulta espera minutos a que se libere antes de correr. Con 1 %
        -- recibe el mínimo que necesita y corre en ~1 s.
        OPTION (MAX_GRANT_PERCENT = 1)
        SQL;

    /*
     * Familias de las clases que el filtro TI lee por lista cerrada (46-22 y
     * 74-22) que se quedan fuera de la copia: si SIGA crea ahí una familia de
     * TI nueva, sus bienes nunca llegarían a GAPTI sin que nadie lo note. Las
     * clases abiertas (74-08 y 95-22) no hace falta mirarlas: una familia nueva
     * ahí sí se copia y sale como pendiente de Categoría.
     */
    private const QUERY_FAMILIAS_FUERA = <<<'SQL'
        SELECT
            p.GRUPO_BIEN AS grupo_bien,
            p.CLASE_BIEN AS clase_bien,
            p.FAMILIA_BIEN AS familia_bien,
            MAX(cat.NOMBRE_ITEM) AS ejemplo_item,
            COUNT(*) AS bienes
        FROM dbo.SIG_PATRIMONIO p
        LEFT JOIN dbo.CATALOGO_BIEN_SERV cat
            ON cat.SEC_EJEC = p.SEC_EJEC AND cat.TIPO_BIEN = p.TIPO_BIEN
           AND cat.GRUPO_BIEN = p.GRUPO_BIEN AND cat.CLASE_BIEN = p.CLASE_BIEN
           AND cat.FAMILIA_BIEN = p.FAMILIA_BIEN AND cat.ITEM_BIEN = p.ITEM_BIEN
        WHERE p.GRUPO_BIEN IN ('46', '74') AND p.CLASE_BIEN = '22'
        GROUP BY p.GRUPO_BIEN, p.CLASE_BIEN, p.FAMILIA_BIEN
        HAVING SUM(CASE WHEN
        SQL . self::FILTRO_TI . <<<'SQL'
            THEN 1 ELSE 0 END) = 0
        OPTION (MAX_GRANT_PERCENT = 1)
        SQL;

    /**
     * @return array{filas: int, filas_anteriores: int, segundos_lectura: float, segundos_escritura: float, umbral_forzado: bool, familias_nuevas: ?list<array>}
     *
     * @throws SigaEspejoRechazado si la copia no pasa la validación (el espejo no se toca).
     */
    public function ejecutar(bool $forzarUmbral = false): array
    {
        $inicio = microtime(true);
        $filas = $this->leer();
        $segundosLectura = round(microtime(true) - $inicio, 1);

        $resultado = ['segundos_lectura' => $segundosLectura]
            + $this->espejo->reemplazar($filas, $forzarUmbral, 'siga:extraer');

        return $resultado + ['familias_nuevas' => $this->revisarFamiliasFuera()];
    }

    /**
     * Guarda (o borra) el aviso de familias fuera del filtro sin revisar. Si
     * la consulta falla, la copia ya quedó hecha: solo se deja en el log.
     *
     * @return list<array{codigo: string, ejemplo_item: ?string, bienes: int}>|null null si no se pudo revisar
     */
    private function revisarFamiliasFuera(): ?array
    {
        try {
            $filas = $this->leerFamiliasFuera();
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $nuevas = [];
        foreach ($filas as $f) {
            $codigo = "{$f->grupo_bien}-{$f->clase_bien}-{$f->familia_bien}";
            if (! in_array($codigo, self::FAMILIAS_FUERA_REVISADAS, true)) {
                $nuevas[] = ['codigo' => $codigo, 'ejemplo_item' => $f->ejemplo_item, 'bienes' => (int) $f->bienes];
            }
        }

        $nuevas
            ? Cache::forever(self::CACHE_FAMILIAS_NUEVAS, ['fecha' => now()->toDateTimeString(), 'familias' => $nuevas])
            : Cache::forget(self::CACHE_FAMILIAS_NUEVAS);

        return $nuevas;
    }

    /** @return list<object> familias de 46-22 y 74-22 sin ningún bien dentro del filtro TI */
    protected function leerFamiliasFuera(): array
    {
        return DB::connection('siga')->select(self::QUERY_FAMILIAS_FUERA);
    }

    /** @return list<object> filas de SIGA con las columnas del espejo */
    protected function leer(): array
    {
        $consultar = fn (string $sql): array => DB::connection('siga')->select($sql);

        return (new SigaNombres($consultar))->completar($consultar(self::QUERY));
    }
}
