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
        self::SEDE_DEPENDENCIA => ['ID', 'SEDE*', 'DEPENDENCIA*', 'ESTADO*', 'OBSERVACIÓN'],
        self::UBICACIONES => ['ID', 'SEDE*', 'UBICACIÓN SUPERIOR', 'NOMBRE*', 'TIPO*', 'CÓDIGO', 'CÓDIGO SIGA', 'DESCRIPCIÓN', 'ESTADO*', 'BIENES', 'OBSERVACIÓN'],
        self::COLABORADORES => ['ID', 'DNI*', 'APELLIDO PATERNO*', 'APELLIDO MATERNO', 'NOMBRES*', 'SEDE', 'DEPENDENCIA', 'CARGO',
            'CONDICIÓN LABORAL*', 'CELULAR', 'CORREO', 'FECHA INGRESO', 'FECHA SALIDA', 'ESTADO*', 'OBSERVACIÓN'],
    ];

    /** Columnas informativas: se exportan pero el importador las ignora. */
    public const SOLO_LECTURA = ['OBSERVACIÓN', 'BIENES'];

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
