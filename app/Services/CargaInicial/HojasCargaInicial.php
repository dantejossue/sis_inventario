<?php

namespace App\Services\CargaInicial;

use Illuminate\Support\Str;

/**
 * Definición compartida del Excel de carga inicial de catálogos (sedes,
 * dependencias, dependencias por sede, ubicaciones y colaboradores): nombres
 * de hojas, columnas y valores permitidos. La usan la plantilla y el importador.
 *
 * Cada hoja trae una columna ID: con ID se actualiza ese registro; sin ID se
 * busca por su clave natural (nombre, DNI...) y, si no existe, se crea.
 * Nada se borra: para dar de baja algo se pone ESTADO = INACTIVO.
 */
final class HojasCargaInicial
{
    public const SEDES = 'Sedes';
    public const DEPENDENCIAS = 'Dependencias';
    public const SEDE_DEPENDENCIA = 'Dependencias por sede';
    public const UBICACIONES = 'Ubicaciones';
    public const COLABORADORES = 'Colaboradores';

    /** Hojas en el orden en que se cargan (cada una puede usar las anteriores). */
    public const ORDEN = [self::SEDES, self::DEPENDENCIAS, self::SEDE_DEPENDENCIA, self::UBICACIONES, self::COLABORADORES];

    /** Columnas por hoja; las marcadas con * son obligatorias. OBSERVACIÓN y BIENES no se cargan. */
    public const COLUMNAS = [
        self::SEDES => ['ID', 'NOMBRE*', 'DIRECCIÓN', 'CÓDIGO SIGA', 'ESTADO*', 'OBSERVACIÓN'],
        self::DEPENDENCIAS => ['ID', 'NOMBRE*', 'DESCRIPCIÓN', 'ESTADO*', 'OBSERVACIÓN'],
        self::SEDE_DEPENDENCIA => ['ID', 'SEDE*', 'DEPENDENCIA*', 'ESTADO*', 'OBSERVACIÓN', 'ID SEDE', 'ID DEPENDENCIA'],
        self::UBICACIONES => ['ID', 'SEDE*', 'UBICACIÓN SUPERIOR', 'NOMBRE*', 'RUTA COMPLETA', 'TIPO*', 'CÓDIGO', 'CÓDIGO SIGA', 'DESCRIPCIÓN', 'ESTADO*', 'UNIR A (ID)', 'BIENES', 'OBSERVACIÓN', 'ID SEDE'],
        self::COLABORADORES => ['ID', 'DNI*', 'APELLIDO PATERNO*', 'APELLIDO MATERNO', 'NOMBRES*', 'SEDE', 'DEPENDENCIA', 'CARGO',
            'CONDICIÓN LABORAL*', 'CELULAR', 'CORREO', 'FECHA INGRESO', 'FECHA SALIDA', 'ESTADO*', 'OBSERVACIÓN', 'ID SEDE', 'ID DEPENDENCIA'],
    ];

    /** Columnas informativas: se exportan pero el importador las ignora. */
    public const SOLO_LECTURA = ['OBSERVACIÓN', 'BIENES', 'ID SEDE', 'ID DEPENDENCIA', 'RUTA COMPLETA'];

    /**
     * Columnas que se cargan pero pueden faltar (Excel generados antes de que existieran).
     * UNIR A (ID): la ubicación de esa fila es una copia de otra; sus bienes pasan a la
     * del ID indicado y la copia se elimina.
     */
    public const OPCIONALES = ['UNIR A (ID)'];

    /**
     * Columnas de nombre que en la plantilla son fórmulas: leen el nombre de la
     * hoja de origen por el ID (columna oculta). Si se corrige el nombre en
     * Sedes o Dependencias, se actualiza solo en las demás hojas.
     * columna => [columna oculta con el ID, hoja de origen]
     */
    public const ENLACES = [
        'SEDE' => ['ID SEDE', self::SEDES],
        'DEPENDENCIA' => ['ID DEPENDENCIA', self::DEPENDENCIAS],
    ];

    /** Propiedad del Excel con la base de datos en que se generó (los ID solo valen ahí). */
    public const PROPIEDAD_ORIGEN = 'gapti_origen';

    public static function origen(): string
    {
        return rtrim((string) config('app.url'), '/') . ' · ' . \Illuminate\Support\Facades\DB::connection()->getDatabaseName();
    }

    public const ESTADOS = ['ACTIVO', 'INACTIVO'];

    public const TIPOS_UBICACION = ['SEDE', 'EDIFICIO', 'PABELLON', 'PISO', 'OFICINA', 'AULA', 'LABORATORIO', 'ALMACEN', 'OTRO'];

    public const CONDICIONES_LABORALES = ['Personal externo', 'Destacado externo', 'Contrato plazo fijo',
        'Contrato plazo indeterminado', 'Nombrado', 'Contrato-CAS'];

    /** Separador de la ruta en UBICACIÓN SUPERIOR (también se acepta ">"). */
    public const SEPARADOR_RUTA = ' › ';

    /** Clave de comparación: sin tildes, mayúsculas y espacios simples. */
    public static function clave(?string $texto): string
    {
        return Str::upper(Str::squish(Str::ascii((string) $texto)));
    }

    /**
     * Texto tal como se guarda: solo sin espacios en los extremos. Los espacios
     * internos se respetan (muchos nombres vienen así del SIGA) para que
     * exportar e importar sin cambios no cambie nada; al comparar se usa clave().
     */
    public static function limpiar(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    /** Nombre de la columna sin el asterisco de obligatoria. */
    public static function nombreColumna(string $columna): string
    {
        return rtrim($columna, '*');
    }

    /** "A › B > C" => ["A", "B", "C"] (sin vacíos). */
    public static function partesRuta(?string $ruta): array
    {
        if ($ruta === null || trim($ruta) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map(fn ($p) => Str::squish($p), preg_split('/\s*(?:›|>)\s*/u', $ruta)),
            fn ($p) => $p !== '',
        ));
    }
}
