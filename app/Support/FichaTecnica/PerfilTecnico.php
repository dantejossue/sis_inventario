<?php

namespace App\Support\FichaTecnica;

use Carbon\Carbon;

/**
 * Perfiles técnicos: qué secciones y campos tiene la ficha técnica de cada
 * tipo de equipo. Es la única definición: de aquí salen la pestaña Técnico,
 * los formularios por sección, su validación, el historial y los reportes
 * (Excel e impresión), así que un campo nuevo se agrega solo en este archivo.
 *
 * Cada campo se guarda en su columna de activo_tecnico si existe (COLUMNAS);
 * si no, en activo_tecnico.atributos (JSON), con la misma clave.
 */
final class PerfilTecnico
{
    /** Columnas de activo_tecnico que guardan campos de la ficha. */
    public const COLUMNAS = [
        'procesador', 'memoria_ram', 'almacenamiento', 'tipo_almacenamiento',
        'sistema_operativo', 'version_sistema_operativo', 'arquitectura',
        'direccion_mac', 'direccion_ip', 'nombre_equipo', 'dominio',
        'licencia_office', 'antivirus', 'accesorios', 'observaciones_tecnicas',
    ];

    public const PERFILES = [
        'COMPUTO' => [
            'nombre'      => 'Cómputo',
            'icono'       => 'bx-desktop',
            'descripcion' => 'PC, all in one, laptop, servidor, tableta',
            'secciones'   => ['hardware', 'sistema', 'red', 'datos_ti'],
            'resumen'     => ['procesador', 'memoria_ram', 'almacenamiento', 'sistema_operativo'],
        ],
        'RED' => [
            'nombre'      => 'Red',
            'icono'       => 'bxs-network-chart',
            'descripcion' => 'Switch, router, access point, firewall, balanceador',
            'secciones'   => ['equipo_red', 'red', 'datos_ti'],
            'resumen'     => ['tipo_equipo_red', 'puertos', 'direccion_ip', 'firmware'],
        ],
        'IMPRESION' => [
            'nombre'      => 'Impresión',
            'icono'       => 'bxs-printer',
            'descripcion' => 'Impresora, multifuncional, impresión especial',
            'secciones'   => ['impresion', 'consumibles', 'red', 'datos_ti'],
            'resumen'     => ['tecnologia_impresion', 'impresion_color', 'direccion_ip', 'contador_paginas'],
        ],
        'ENERGIA' => [
            'nombre'      => 'Energía',
            'icono'       => 'bxs-plug',
            'descripcion' => 'UPS, estabilizador',
            'secciones'   => ['energia', 'baterias', 'datos_ti'],
            'resumen'     => ['tipo_ups', 'capacidad_va', 'autonomia_min', 'fecha_cambio_baterias'],
        ],
        'ALMACENAMIENTO' => [
            'nombre'      => 'Almacenamiento',
            'icono'       => 'bxs-hdd',
            'descripcion' => 'NAS, disco externo, cabina de discos',
            'secciones'   => ['almacenamiento', 'red', 'datos_ti'],
            'resumen'     => ['almacenamiento', 'tipo_almacenamiento', 'interfaz_almacenamiento', 'direccion_ip'],
        ],
    ];

    /**
     * Secciones editables. Tipos de campo: texto, texto_largo, numero, opcion,
     * si_no, fecha. 'unidad' se muestra junto al valor numérico.
     */
    public const SECCIONES = [
        'hardware' => [
            'titulo' => 'Hardware',
            'icono'  => 'bx-chip',
            'ayuda'  => 'Procesador, memoria y disco del equipo.',
            'campos' => [
                'procesador'          => ['label' => 'Procesador', 'tipo' => 'texto', 'max' => 150, 'ejemplo' => 'Intel Core i5-8500T'],
                'memoria_ram'         => ['label' => 'Memoria RAM', 'tipo' => 'texto', 'max' => 60, 'ejemplo' => '8 GB DDR4'],
                'almacenamiento'      => ['label' => 'Almacenamiento', 'tipo' => 'texto', 'max' => 100, 'ejemplo' => '256 GB + 1 TB'],
                'tipo_almacenamiento' => ['label' => 'Tipo de disco', 'tipo' => 'opcion', 'opciones' => [
                    'SSD' => 'SSD', 'NVME' => 'SSD NVMe', 'HDD' => 'HDD', 'MIXTO' => 'Mixto (SSD + HDD)', 'EMMC' => 'eMMC', 'OTRO' => 'Otro',
                ]],
            ],
        ],
        'sistema' => [
            'titulo' => 'Sistema y licencias',
            'icono'  => 'bx-window-alt',
            'ayuda'  => 'Sistema operativo, ofimática y antivirus.',
            'campos' => [
                'sistema_operativo'         => ['label' => 'Sistema operativo', 'tipo' => 'texto', 'max' => 150, 'ejemplo' => 'Windows 11 Pro'],
                'version_sistema_operativo' => ['label' => 'Versión', 'tipo' => 'texto', 'max' => 100, 'ejemplo' => '23H2'],
                'arquitectura'              => ['label' => 'Arquitectura', 'tipo' => 'opcion', 'opciones' => [
                    '64 bits' => '64 bits', '32 bits' => '32 bits', 'ARM64' => 'ARM64',
                ]],
                'licencia_office' => ['label' => 'Licencia de Office', 'tipo' => 'texto', 'max' => 100, 'ejemplo' => 'Office LTSC 2021'],
                'antivirus'       => ['label' => 'Antivirus', 'tipo' => 'texto', 'max' => 100, 'ejemplo' => 'ESET Endpoint Security'],
            ],
        ],
        'red' => [
            'titulo' => 'Red',
            'icono'  => 'bx-wifi',
            'ayuda'  => 'Cómo se identifica el equipo en la red.',
            'campos' => [
                'nombre_equipo' => ['label' => 'Nombre en la red', 'tipo' => 'texto', 'max' => 100, 'ejemplo' => 'LAB01-PC05'],
                'direccion_ip'  => ['label' => 'Dirección IP', 'tipo' => 'texto', 'max' => 60, 'ejemplo' => '10.10.20.41'],
                'direccion_mac' => ['label' => 'Dirección MAC', 'tipo' => 'texto', 'max' => 60, 'ejemplo' => 'A4:5D:36:7C:10:2E'],
                'dominio'       => ['label' => 'Dominio o grupo de trabajo', 'tipo' => 'texto', 'max' => 100, 'ejemplo' => 'WORKGROUP', 'perfiles' => ['COMPUTO']],
                'conexion_red'  => ['label' => 'Conexión', 'tipo' => 'opcion', 'opciones' => [
                    'CABLEADA' => 'Cableada', 'WIFI' => 'Wi-Fi', 'AMBAS' => 'Cableada y Wi-Fi', 'USB' => 'Solo USB', 'NINGUNA' => 'Sin conexión a red',
                ]],
            ],
        ],
        'equipo_red' => [
            'titulo' => 'Equipo de red',
            'icono'  => 'bxs-network-chart',
            'ayuda'  => 'Tipo de equipo, puertos y firmware.',
            'campos' => [
                'tipo_equipo_red' => ['label' => 'Tipo de equipo', 'tipo' => 'opcion', 'opciones' => [
                    'SWITCH' => 'Switch', 'ROUTER' => 'Router', 'ACCESS_POINT' => 'Access point', 'FIREWALL' => 'Firewall',
                    'BALANCEADOR' => 'Balanceador de carga', 'CONTROLADOR' => 'Controlador inalámbrico', 'OTRO' => 'Otro',
                ]],
                'puertos'           => ['label' => 'Puertos', 'tipo' => 'numero', 'min' => 0, 'max' => 1000],
                'velocidad_puertos' => ['label' => 'Velocidad de puertos', 'tipo' => 'opcion', 'opciones' => [
                    '100M' => '100 Mbps', '1G' => '1 Gbps', '10G' => '10 Gbps', 'MIXTA' => 'Mixta',
                ]],
                'poe'          => ['label' => 'Soporta PoE', 'tipo' => 'si_no'],
                'administrable' => ['label' => 'Administrable', 'tipo' => 'si_no'],
                'firmware'     => ['label' => 'Firmware', 'tipo' => 'texto', 'max' => 100, 'ejemplo' => '15.2(7)E8'],
            ],
        ],
        'impresion' => [
            'titulo' => 'Impresión',
            'icono'  => 'bxs-printer',
            'ayuda'  => 'Tecnología y capacidades de impresión.',
            'campos' => [
                'tecnologia_impresion' => ['label' => 'Tecnología', 'tipo' => 'opcion', 'opciones' => [
                    'LASER' => 'Láser', 'TINTA' => 'Inyección de tinta', 'TERMICA' => 'Térmica', 'MATRICIAL' => 'Matricial',
                    '3D' => '3D', 'SUBLIMACION' => 'Sublimación / retransferencia', 'OTRA' => 'Otra',
                ]],
                'impresion_color' => ['label' => 'Imprime a color', 'tipo' => 'si_no'],
                'duplex'          => ['label' => 'Impresión a doble cara', 'tipo' => 'si_no'],
                'formato_maximo'  => ['label' => 'Formato máximo', 'tipo' => 'opcion', 'opciones' => [
                    'A4' => 'A4', 'OFICIO' => 'Oficio', 'A3' => 'A3', 'TARJETA' => 'Tarjeta', 'OTRO' => 'Otro',
                ]],
            ],
        ],
        'consumibles' => [
            'titulo' => 'Consumibles y contador',
            'icono'  => 'bx-droplet',
            'ayuda'  => 'Tóner o tinta que usa y la lectura del contador de páginas.',
            'campos' => [
                'modelo_consumible'   => ['label' => 'Tóner o tinta', 'tipo' => 'texto', 'max' => 100, 'ejemplo' => 'TK-3190'],
                'rendimiento_paginas' => ['label' => 'Rendimiento', 'tipo' => 'numero', 'min' => 0, 'max' => 10000000, 'unidad' => 'páginas'],
                'contador_paginas'    => ['label' => 'Contador de páginas', 'tipo' => 'numero', 'min' => 0, 'max' => 100000000, 'unidad' => 'páginas'],
                'fecha_contador'      => ['label' => 'Fecha de la lectura', 'tipo' => 'fecha'],
            ],
        ],
        'energia' => [
            'titulo' => 'Energía',
            'icono'  => 'bxs-plug',
            'ayuda'  => 'Tipo, capacidad y autonomía.',
            'campos' => [
                'tipo_ups' => ['label' => 'Tipo', 'tipo' => 'opcion', 'opciones' => [
                    'ONLINE' => 'UPS online', 'INTERACTIVA' => 'UPS interactiva', 'STANDBY' => 'UPS standby',
                    'ESTABILIZADOR' => 'Estabilizador', 'SUPRESOR' => 'Supresor de picos', 'OTRO' => 'Otro',
                ]],
                'capacidad_va'  => ['label' => 'Capacidad', 'tipo' => 'numero', 'min' => 0, 'max' => 1000000, 'unidad' => 'VA'],
                'potencia_w'    => ['label' => 'Potencia', 'tipo' => 'numero', 'min' => 0, 'max' => 1000000, 'unidad' => 'W'],
                'autonomia_min' => ['label' => 'Autonomía', 'tipo' => 'numero', 'min' => 0, 'max' => 10000, 'unidad' => 'min'],
                'tomas'         => ['label' => 'Tomas de salida', 'tipo' => 'numero', 'min' => 0, 'max' => 100],
            ],
        ],
        'baterias' => [
            'titulo' => 'Baterías',
            'icono'  => 'bx-battery',
            'ayuda'  => 'Baterías instaladas y su último cambio.',
            'campos' => [
                'cantidad_baterias'     => ['label' => 'Cantidad', 'tipo' => 'numero', 'min' => 0, 'max' => 500],
                'modelo_bateria'        => ['label' => 'Modelo de batería', 'tipo' => 'texto', 'max' => 100, 'ejemplo' => '12 V 9 Ah'],
                'fecha_cambio_baterias' => ['label' => 'Último cambio', 'tipo' => 'fecha'],
            ],
        ],
        'almacenamiento' => [
            'titulo' => 'Almacenamiento',
            'icono'  => 'bxs-hdd',
            'ayuda'  => 'Capacidad, discos e interfaz.',
            'campos' => [
                'almacenamiento'          => ['label' => 'Capacidad', 'tipo' => 'texto', 'max' => 100, 'ejemplo' => '4 TB'],
                'tipo_almacenamiento'     => ['label' => 'Tipo de disco', 'tipo' => 'opcion', 'opciones' => [
                    'HDD' => 'HDD', 'SSD' => 'SSD', 'NVME' => 'SSD NVMe', 'MIXTO' => 'Mixto', 'OTRO' => 'Otro',
                ]],
                'interfaz_almacenamiento' => ['label' => 'Interfaz', 'tipo' => 'opcion', 'opciones' => [
                    'USB' => 'USB', 'RED' => 'Red (NAS)', 'SATA' => 'SATA', 'SAS' => 'SAS', 'FIBRA' => 'Fibra (SAN)', 'OTRA' => 'Otra',
                ]],
                'bahias' => ['label' => 'Bahías', 'tipo' => 'numero', 'min' => 0, 'max' => 200],
                'raid'   => ['label' => 'RAID', 'tipo' => 'texto', 'max' => 50, 'ejemplo' => 'RAID 5'],
            ],
        ],
        'datos_ti' => [
            'titulo' => 'Accesorios y observaciones',
            'icono'  => 'bx-notepad',
            'ayuda'  => 'Lo que acompaña al equipo y notas de TI.',
            'campos' => [
                'accesorios'             => ['label' => 'Accesorios', 'tipo' => 'texto', 'max' => 255, 'ejemplo' => 'Cargador, cable de red'],
                'observaciones_tecnicas' => ['label' => 'Observaciones técnicas', 'tipo' => 'texto_largo', 'max' => 1000],
            ],
        ],
    ];

    public static function existe(?string $perfil): bool
    {
        return $perfil !== null && isset(self::PERFILES[$perfil]);
    }

    /** [clave => nombre] para selects. */
    public static function opciones(): array
    {
        return array_map(fn ($p) => $p['nombre'], self::PERFILES);
    }

    public static function nombre(?string $perfil): ?string
    {
        return self::PERFILES[$perfil]['nombre'] ?? null;
    }

    public static function icono(?string $perfil): string
    {
        return self::PERFILES[$perfil]['icono'] ?? 'bx-chip';
    }

    /** Claves de las secciones del perfil, en orden. */
    public static function secciones(string $perfil): array
    {
        return self::PERFILES[$perfil]['secciones'] ?? [];
    }

    public static function tieneSeccion(string $perfil, string $seccion): bool
    {
        return in_array($seccion, self::secciones($perfil), true);
    }

    public static function seccion(string $seccion): array
    {
        return self::SECCIONES[$seccion];
    }

    /** Campos de una sección que aplican al perfil. */
    public static function campos(string $perfil, string $seccion): array
    {
        return array_filter(
            self::SECCIONES[$seccion]['campos'] ?? [],
            fn ($c) => ! isset($c['perfiles']) || in_array($perfil, $c['perfiles'], true),
        );
    }

    /** Todos los campos del perfil [clave => definición], en el orden de sus secciones. */
    public static function camposDelPerfil(string $perfil): array
    {
        $campos = [];
        foreach (self::secciones($perfil) as $seccion) {
            $campos += self::campos($perfil, $seccion);
        }

        return $campos;
    }

    public static function esColumna(string $campo): bool
    {
        return in_array($campo, self::COLUMNAS, true);
    }

    /** Etiqueta de un campo en cualquier sección (para el historial). */
    public static function etiqueta(string $campo): string
    {
        foreach (self::SECCIONES as $s) {
            if (isset($s['campos'][$campo])) {
                return $s['campos'][$campo]['label'];
            }
        }

        return ucfirst(str_replace('_', ' ', $campo));
    }

    public static function definicion(string $campo): ?array
    {
        foreach (self::SECCIONES as $s) {
            if (isset($s['campos'][$campo])) {
                return $s['campos'][$campo];
            }
        }

        return null;
    }

    /** Reglas de validación de una sección (todos los campos son opcionales). */
    public static function reglas(string $perfil, string $seccion): array
    {
        $reglas = [];
        foreach (self::campos($perfil, $seccion) as $clave => $c) {
            $reglas[$clave] = match ($c['tipo']) {
                'numero'  => ['nullable', 'integer', 'min:' . ($c['min'] ?? 0), 'max:' . ($c['max'] ?? PHP_INT_MAX)],
                'opcion'  => ['nullable', 'in:' . implode(',', array_keys($c['opciones']))],
                'si_no'   => ['nullable', 'in:0,1'],
                'fecha'   => ['nullable', 'date', 'before_or_equal:today'],
                default   => ['nullable', 'string', 'max:' . ($c['max'] ?? 255)],
            };
        }

        return $reglas;
    }

    /** Nombres legibles de los campos para los mensajes de validación. */
    public static function atributosValidacion(string $perfil, string $seccion): array
    {
        return array_map(fn ($c) => mb_strtolower($c['label']), self::campos($perfil, $seccion));
    }

    /** Normaliza un valor recibido del formulario al tipo del campo. */
    public static function normalizar(array $definicion, mixed $valor): mixed
    {
        if ($valor === null || (is_string($valor) && trim($valor) === '')) {
            return null;
        }

        return match ($definicion['tipo']) {
            'numero' => (int) $valor,
            'si_no'  => (bool) (int) $valor,
            'fecha'  => Carbon::parse($valor)->toDateString(),
            default  => trim((string) $valor),
        };
    }

    /** Compara valores de la ficha sin que 1 y "1" o 0 y false cuenten como cambio. */
    public static function distinto(mixed $actual, mixed $nuevo): bool
    {
        $vacio = fn ($v) => $v === null || $v === '';
        if ($vacio($actual) || $vacio($nuevo)) {
            return $vacio($actual) !== $vacio($nuevo);
        }

        return is_bool($nuevo) || is_bool($actual)
            ? (bool) $actual !== (bool) $nuevo
            : (string) $actual !== (string) $nuevo;
    }

    /** Valor legible para pantalla, impresión y Excel. Null si está vacío. */
    public static function mostrar(array $definicion, mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return match ($definicion['tipo']) {
            'opcion' => $definicion['opciones'][$valor] ?? (string) $valor,
            'si_no'  => $valor ? 'Sí' : 'No',
            'fecha'  => Carbon::parse($valor)->format('d/m/Y'),
            'numero' => number_format((int) $valor, 0, ',', ' ') . (isset($definicion['unidad']) ? ' ' . $definicion['unidad'] : ''),
            default  => (string) $valor,
        };
    }
}
