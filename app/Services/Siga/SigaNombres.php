<?php

namespace App\Services\Siga;

use Closure;

/**
 * Completa en las filas del espejo el nombre de cada código de SIGA (sede,
 * centro de costo, personas, ambiente, marca, familia, cuenta, ...) leyendo
 * sus catálogos aparte, en vez de unirlos en la consulta de bienes.
 *
 * Por qué aparte: con ~20 joins SQL Server pide una reserva de memoria que un
 * Express con poca RAM libre no tiene, y la consulta espera minutos
 * (RESOURCE_SEMAPHORE) o lee de disco página a página. Los catálogos son
 * tablas chicas que se leen enteras sin joins; el cruce se hace aquí, por la
 * llave primaria de cada catálogo, así que nunca duplica ni pierde filas.
 * Un código sin fila en su catálogo deja el nombre en null.
 */
class SigaNombres
{
    /**
     * columna de nombre => [consulta del catálogo, columnas de la fila que forman la llave].
     * La consulta devuelve las columnas de la llave (en el mismo orden) y "nombre".
     */
    public const CATALOGOS = [
        'grupo_nombre' => [
            'SELECT tipo_bien, grupo_bien, nombre_grupo AS nombre FROM dbo.GRUPO_BIEN_SERV',
            ['tipo_bien', 'grupo_bien'],
        ],
        'clase_nombre' => [
            'SELECT tipo_bien, grupo_bien, clase_bien, nombre_clase AS nombre FROM dbo.CLASE_BIEN_SERV',
            ['tipo_bien', 'grupo_bien', 'clase_bien'],
        ],
        'familia_nombre' => [
            'SELECT tipo_bien, grupo_bien, clase_bien, familia_bien, nombre_fam AS nombre FROM dbo.FAMILIA_BIEN_SERV',
            ['tipo_bien', 'grupo_bien', 'clase_bien', 'familia_bien'],
        ],
        'tipo_patrimonio_nombre' => [
            'SELECT tipo_patrim, clase_patrim, descripcion AS nombre FROM dbo.SIG_TIPO_PATRIMONIO',
            ['tipo_patrim', 'clase_patrim'],
        ],
        'subtipo_nombre' => [
            'SELECT tipo_patrim, clase_patrim, subtipo, nombre_subtipo AS nombre FROM dbo.SIG_SUBTIPOS_PATRIMONIO',
            ['tipo_patrim', 'clase_patrim', 'subtipo'],
        ],
        'pais_nombre' => [
            'SELECT pais, nombre FROM dbo.PAIS',
            ['pais'],
        ],
        'marca_nombre' => [
            'SELECT TIPO_MARCA, MARCA, NOMBRE AS nombre FROM dbo.MARCA',
            ['tipo_marca', 'marca'],
        ],
        'estado_conserv_nombre' => [
            'SELECT ESTADO_CONSERV, DESCRIPCION AS nombre FROM dbo.MP_ESTADO',
            ['estado_conserv'],
        ],
        'estado_conserv_fin_nombre' => [
            'SELECT ESTADO_CONSERV, DESCRIPCION AS nombre FROM dbo.MP_ESTADO',
            ['estado_conserv_fin'],
        ],
        'causal_baja_nombre' => [
            'SELECT TIPO_CAUSAL, CLASE_CAUSAL, CAUSAL_BAJA AS nombre FROM dbo.SIG_CAUSAL_BAJA',
            ['tipo_causal', 'clase_causal'],
        ],
        'proveedor_nombre' => [
            'SELECT PROVEEDOR, NOMBRE_PROV AS nombre FROM dbo.SIG_CONTRATISTAS',
            ['proveedor'],
        ],
        'forma_ingreso' => [
            'SELECT TIPO_MOVIMTO, TIPO_TRANSAC, NOMBRE_MOVIMTO AS nombre FROM dbo.SIG_TIPO_MOVIMIENTO',
            ['tipo_mov_ingr', 'tipo_tran_ingr'],
        ],
        'almacen_nombre' => [
            'SELECT sec_ejec, ALMACEN, SEC_ALMACEN, NOMBRE_ALM AS nombre FROM dbo.SIG_ALMACEN',
            ['sec_ejec', 'almacen', 'sec_almacen'],
        ],
        'cuenta_nombre' => [
            'SELECT ANO_EJE, MAYOR, SUB_CTA, NOMBRE AS nombre FROM dbo.PLAN_CTB_SUB_CTA',
            ['ano_eje', 'mayor', 'sub_cta'],
        ],
        'ubicac_fisica' => [
            'SELECT TIPO_UBICAC, COD_UBICAC, UBICAC_FISICA AS nombre FROM dbo.SIG_UBICAC_FISICA',
            ['tipo_ubicac', 'cod_ubicac'],
        ],
        'sede_nombre' => [
            'SELECT sede, pliego, nombre_sede AS nombre FROM dbo.SIG_SEDES',
            ['sede', 'pliego'],
        ],
        'centro_costo_nombre' => [
            'SELECT ANO_EJE, SEC_EJEC, CENTRO_COSTO, NOMBRE_DEPEND AS nombre FROM dbo.SIG_CENTRO_COSTO',
            ['ano_eje', 'sec_ejec', 'centro_costo'],
        ],
        'empleado_final_nombre' => [
            'SELECT sec_ejec, empleado, nombre_completo AS nombre FROM dbo.SIG_PERSONAL',
            ['sec_ejec', 'empleado_final'],
        ],
        'empleado_nombre' => [
            'SELECT sec_ejec, empleado, nombre_completo AS nombre FROM dbo.SIG_PERSONAL',
            ['sec_ejec', 'empleado'],
        ],
    ];

    /** @param  Closure(string): iterable<object>  $consultar  ejecuta una consulta en SIGA */
    public function __construct(private readonly Closure $consultar) {}

    /**
     * @param  list<object>  $filas
     * @return list<object> las mismas filas con las columnas de nombre puestas
     */
    public function completar(array $filas): array
    {
        $cache = [];

        foreach (self::CATALOGOS as $columna => [$sql, $llave]) {
            $mapa = $cache[$sql] ??= $this->mapa($sql);

            foreach ($filas as $fila) {
                $fila->{$columna} = $mapa[self::clave(array_map(fn (string $c) => $fila->{$c} ?? null, $llave))] ?? null;
            }
        }

        return $filas;
    }

    /** @return array<string, string|null> llave => nombre */
    private function mapa(string $sql): array
    {
        $mapa = [];
        foreach (($this->consultar)($sql) as $registro) {
            $valores = array_values((array) $registro);
            $nombre = array_pop($valores);
            $mapa[self::clave($valores)] = $nombre === null ? null : trim((string) $nombre);
        }

        return $mapa;
    }

    /**
     * Llave comparable entre la fila y el catálogo: SIGA guarda algunos
     * códigos como número y otros como texto ("08" frente a 8), así que los
     * números se comparan sin ceros a la izquierda ni decimales en cero.
     */
    public static function clave(array $valores): string
    {
        return implode('|', array_map(function ($v): string {
            $v = trim((string) $v);

            return preg_match('/^-?\d+(\.0+)?$/', $v) === 1 ? (string) (int) $v : $v;
        }, $valores));
    }
}
