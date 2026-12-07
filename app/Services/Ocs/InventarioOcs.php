<?php

namespace App\Services\Ocs;

use Carbon\Carbon;

/**
 * Interpreta el inventario de un equipo tal como lo da una FuenteOcs y lo
 * traduce a lo que usa GAPTI:
 *
 * - equipo():      datos para ocs_equipos (identificación y vínculo).
 * - ficha():       campos de activo_tecnico que OCS detecta (columnas y atributos).
 * - componentes(): filas para tecnico_componentes, con etiquetas legibles.
 *
 * Todo lo que no se puede deducir con seguridad queda en null (por ejemplo, el
 * tipo de disco si el modelo no dice SSD ni NVMe): mejor vacío que inventado.
 */
final class InventarioOcs
{
    /** Tipos de componente, en el orden en que se muestran. */
    public const TIPOS = [
        'CPU'         => 'Procesadores',
        'MEMORIA'     => 'Memorias',
        'DISCO'       => 'Discos',
        'VOLUMEN'     => 'Volúmenes',
        'VIDEO'       => 'Tarjetas de video',
        'RED'         => 'Interfaces de red',
        'MONITOR'     => 'Monitores',
        'ENTRADA'     => 'Teclados y mouse',
        'IMPRESORA'   => 'Impresoras instaladas',
        'SONIDO'      => 'Sonido',
        'CONTROLADOR' => 'Controladores',
        'RANURA'      => 'Ranuras',
        'PUERTO'      => 'Puertos',
        'BATERIA'     => 'Baterías',
        'USB'         => 'Dispositivos USB',
        'MODEM'       => 'Módems',
        'VIRTUAL'     => 'Máquinas virtuales',
        'SIM'         => 'SIM',
    ];

    /**
     * Orden de las columnas al mostrar cada tipo (MySQL guarda el JSON con
     * las claves reordenadas). Las que no estén aquí van después, y Cantidad al final.
     */
    public const COLUMNAS = [
        'CPU'       => ['Modelo', 'Fabricante', 'Núcleos', 'Hilos', 'Velocidad', 'Socket'],
        'MEMORIA'   => ['Ranura', 'Capacidad', 'Tipo', 'Velocidad', 'Serie'],
        'DISCO'     => ['Modelo', 'Tipo', 'Capacidad', 'Serie', 'Firmware'],
        'VOLUMEN'   => ['Unidad', 'Sistema de archivos', 'Total', 'Libre', 'Uso'],
        'VIDEO'     => ['Nombre', 'Chipset', 'Memoria', 'Resolución'],
        'RED'       => ['Interfaz', 'Tipo', 'MAC', 'IP', 'Máscara', 'Puerta de enlace', 'Velocidad', 'Estado'],
        'MONITOR'   => ['Fabricante', 'Modelo', 'Descripción', 'Serie'],
        'ENTRADA'   => ['Tipo', 'Descripción', 'Fabricante', 'Conexión'],
        'IMPRESORA' => ['Nombre', 'Driver', 'Puerto', 'En red'],
        'SONIDO'    => ['Nombre', 'Fabricante'],
    ];

    /** Columnas de un grupo de componentes en orden de presentación. */
    public static function ordenarColumnas(string $tipo, array $columnas): array
    {
        $preferidas = self::COLUMNAS[$tipo] ?? [];
        usort($columnas, function ($a, $b) use ($preferidas) {
            $pos = fn ($c) => $c === 'Cantidad' ? PHP_INT_MAX : (($i = array_search($c, $preferidas, true)) === false ? 1000 : $i);

            return [$pos($a), $a] <=> [$pos($b), $b];
        });

        return $columnas;
    }

    /** Series que los fabricantes dejan de relleno: no sirven para identificar. */
    private const SERIES_DE_RELLENO = [
        'DEFAULTSTRING', 'TOBEFILLEDBYO.E.M.', 'SYSTEMSERIALNUMBER', 'NONE', 'NOTAPPLICABLE',
        'N/A', 'NA', 'UNKNOWN', '0', '00000000', '0123456789', 'CHASSISSERIALNUMBER', 'INVALID', 'O.E.M.',
    ];

    /** Valores que el agente pone cuando no sabe: se tratan como vacíos. */
    private const DESCONOCIDOS = ['UNKNOWN', 'NA', 'N/A', 'NONE', 'NULL', '(STANDARD DISK DRIVES)', '(STANDARD SYSTEM DEVICES)'];

    /** Adaptadores que no son una tarjeta física (filtros de Windows, VPN, virtualización). */
    private const RED_VIRTUAL = '/-\d{4}$|MINIPORT|WI-FI DIRECT|HYPER-V|VIRTUALBOX|VMWARE|LOOPBACK|TAP-WINDOWS|TAILSCALE|WIREGUARD|BLUETOOTH|KERNEL DEBUG|TEREDO|ISATAP|6TO4|PSEUDO/i';

    /** Impresoras que en realidad son programas (PDF, OneNote, fax…). */
    private const IMPRESORA_VIRTUAL = '/PDF|ONENOTE|XPS|\bFAX\b|ANYDESK|SNAGIT|CUTEWRITER/i';

    private function __construct(
        private readonly array $hardware,
        private readonly array $tablas,
        private readonly array $software,
        private readonly string $campoCodigo,
    ) {}

    public static function desde(array $inventario, string $campoCodigo = 'fields_3'): self
    {
        return new self(
            (array) ($inventario['hardware'] ?? []),
            (array) ($inventario['tablas'] ?? []),
            (array) ($inventario['software'] ?? []),
            $campoCodigo,
        );
    }

    // ── Identificación ───────────────────────────────────────────────

    public function ocsId(): int
    {
        return (int) $this->h('ID');
    }

    /** Datos para ocs_equipos. */
    public function equipo(): array
    {
        $bios    = $this->primera('bios');
        $cuenta  = $this->primera('accountinfo');

        return [
            'ocs_id'             => $this->ocsId(),
            'deviceid'           => $this->texto($this->h('DEVICEID'), 255),
            'nombre'             => $this->texto($this->h('NAME'), 255),
            'tag'                => $this->texto($cuenta['TAG'] ?? null, 100),
            'codigo_patrimonial' => $this->texto($cuenta[$this->campoCodigo] ?? null, 100),
            'serie'              => $this->serie(),
            'fabricante'         => $this->texto($bios['SMANUFACTURER'] ?? null, 150),
            'modelo'             => $this->texto($bios['SMODEL'] ?? null, 150),
            'sistema_operativo'  => $this->texto($this->sistemaOperativo(), 150),
            'ip'                 => $this->texto($this->h('IPADDR'), 60),
            'usuario'            => $this->texto($this->h('USERID'), 150),
            'ultimo_inventario'  => $this->fecha($this->h('LASTDATE')),
            'ultimo_contacto'    => $this->fecha($this->h('LASTCOME')),
        ];
    }

    /** Serie del equipo según la BIOS; null si es un valor de relleno. */
    public function serie(): ?string
    {
        $serie = trim((string) ($this->primera('bios')['SSN'] ?? ''));
        $clave = mb_strtoupper(preg_replace('/\s+/', '', $serie));

        return $serie === '' || in_array($clave, self::SERIES_DE_RELLENO, true) ? null : mb_substr($serie, 0, 150);
    }

    // ── Ficha técnica ────────────────────────────────────────────────

    /** Campos de la ficha detectados: [campo => valor]. Solo los que OCS conoce. */
    public function ficha(): array
    {
        [$almacenamiento, $tipoDisco] = $this->almacenamiento();

        $campos = [
            'procesador'                => $this->texto($this->procesador(), 150),
            'memoria_ram'               => $this->memoriaRam(),
            'almacenamiento'            => $this->texto($almacenamiento, 100),
            'tipo_almacenamiento'       => $tipoDisco,
            'sistema_operativo'         => $this->texto($this->sistemaOperativo(), 150),
            'version_sistema_operativo' => $this->texto($this->h('OSVERSION'), 100),
            'arquitectura'              => $this->arquitectura(),
            'nombre_equipo'             => $this->texto($this->h('NAME'), 100),
            'direccion_ip'              => $this->texto($this->h('IPADDR'), 60),
            'direccion_mac'             => $this->texto($this->mac(), 60),
            'dominio'                   => $this->texto($this->h('WORKGROUP') ?: $this->h('USERDOMAIN'), 100),
            'conexion_red'              => $this->conexion(),
        ];

        return array_filter($campos, fn ($v) => $v !== null && $v !== '');
    }

    /** Datos de la ficha que solo informa OCS (no se muestran en las secciones editables). */
    public function detectado(): array
    {
        $bios  = $this->primera('bios');
        // Sin modelo de placa, el fabricante solo repite el del equipo.
        $placa = trim((string) ($bios['MMODEL'] ?? '')) === '' ? '' : trim(($bios['MMANUFACTURER'] ?? '') . ' ' . $bios['MMODEL']);

        return [
            'usuario_detectado'    => $this->texto($this->h('USERID'), 150),
            'fabricante_detectado' => $this->texto($bios['SMANUFACTURER'] ?? null, 150),
            'placa_madre'          => $this->texto($placa, 150),
            'serial_bios'          => $this->serie(),
        ];
    }

    private function procesador(): ?string
    {
        $cpu    = $this->primera('cpus');
        $nombre = $cpu['TYPE'] ?? $this->h('PROCESSORT');

        return $nombre ? $this->limpiarCpu($nombre) : null;
    }

    private function limpiarCpu(string $nombre): string
    {
        $nombre = preg_replace('/\((R|TM|C)\)|®|™/i', '', $nombre);
        $nombre = preg_replace('/\s+CPU\s+@/i', ' @', $nombre);

        return trim(preg_replace('/\s+/', ' ', $nombre));
    }

    private function memoriaRam(): ?string
    {
        $modulos = array_filter($this->filas('memories'), fn ($m) => (int) ($m['CAPACITY'] ?? 0) > 0);
        $mb      = array_sum(array_map(fn ($m) => (int) $m['CAPACITY'], $modulos)) ?: (int) $this->h('MEMORY');
        if ($mb <= 0) {
            return null;
        }

        $tipo = collect($modulos)->pluck('TYPE')->map(fn ($t) => trim((string) $t))
            ->filter(fn ($t) => preg_match('/^(LP)?DDR\d?|^SDRAM/i', $t))->unique()->implode('/');

        return trim(round($mb / 1024) . ' GB ' . $tipo);
    }

    /** [texto, tipo] del almacenamiento: "256 GB + 1 TB", 'NVME'|'SSD'|null. */
    private function almacenamiento(): array
    {
        $discos = $this->discos();
        if (! $discos) {
            return [null, null];
        }

        $texto = implode(' + ', array_map(fn ($d) => $this->tamano($d['mb']), $discos));
        $tipos = array_unique(array_column($discos, 'tipo'));

        $tipo = match (true) {
            in_array(null, $tipos, true) => null,
            $tipos === ['NVME'] => 'NVME',
            default => 'SSD',
        };

        return [$texto, $tipo];
    }

    /** Discos físicos fijos: [modelo, mb, tipo ('NVME'|'SSD'|null), serie, firmware]. */
    private function discos(): array
    {
        $discos = [];
        foreach ($this->filas('storages') as $s) {
            $mb   = (int) ($s['DISKSIZE'] ?? 0);
            $tipo = mb_strtoupper(($s['TYPE'] ?? '') . ' ' . ($s['DESCRIPTION'] ?? ''));
            if ($mb <= 0 || preg_match('/REMOVABLE|USB|CD|DVD|FLOPPY|EXTERNAL/', $tipo)) {
                continue;
            }
            $texto = mb_strtoupper(($s['MODEL'] ?? '') . ' ' . ($s['NAME'] ?? '') . ' ' . ($s['DESCRIPTION'] ?? ''));
            // En Windows MODEL suele ser la ruta del dispositivo (//./PHYSICALDRIVE0) y el modelo real va en NAME.
            $modelo = collect([$s['MODEL'] ?? null, $s['NAME'] ?? null])
                ->map(fn ($m) => $this->v(['m' => $m], 'm'))
                ->first(fn ($m) => $m !== null && ! preg_match('~^[/\x5C]{2}\.[/\x5C]~', $m));
            $discos[] = [
                'modelo'   => (string) $modelo,
                'mb'       => $mb,
                'tipo'     => str_contains($texto, 'NVME') ? 'NVME' : (str_contains($texto, 'SSD') ? 'SSD' : null),
                'serie'    => rtrim(trim((string) ($s['SERIALNUMBER'] ?? '')), '.'),
                'firmware' => trim((string) ($s['FIRMWARE'] ?? '')),
            ];
        }

        return $discos;
    }

    /** MiB (como los da el agente) a tamaño comercial: 244198 → "256 GB", 953869 → "1 TB". */
    private function tamano(int $mib): string
    {
        $gb = $mib * 1.048576 / 1000;

        return $gb >= 1000
            ? rtrim(rtrim(number_format($gb / 1000, 1, '.', ''), '0'), '.') . ' TB'
            : round($gb) . ' GB';
    }

    private function sistemaOperativo(): ?string
    {
        $os = trim((string) $this->h('OSNAME'));

        return $os === '' ? null : trim(preg_replace('/^Microsoft\s+/i', '', $os));
    }

    private function arquitectura(): ?string
    {
        $arch = mb_strtoupper((string) $this->h('ARCH') . ' ' . ($this->primera('cpus')['CPUARCH'] ?? ''));

        return match (true) {
            str_contains($arch, 'ARM')                                      => 'ARM64',
            (bool) preg_match('/64/', $arch)                                => '64 bits',
            (bool) preg_match('/32|X86|I[3-6]86/', $arch)                   => '32 bits',
            default                                                         => null,
        };
    }

    /** Interfaces físicas: sin las virtuales, sin MAC vacía y sin repetir. */
    private function interfaces(): array
    {
        $vistas = [];
        $lista  = [];
        foreach ($this->filas('networks') as $n) {
            $mac = mb_strtoupper(trim((string) ($n['MACADDR'] ?? '')));
            if ((int) ($n['VIRTUALDEV'] ?? 0)
                || preg_match(self::RED_VIRTUAL, (string) ($n['DESCRIPTION'] ?? ''))
                || $mac === '' || preg_match('/^(00|02):00:00:00:00:00$/', $mac)) {
                continue;
            }
            $clave = $mac . '|' . ($n['IPADDRESS'] ?? '');
            if (isset($vistas[$clave])) {
                continue;
            }
            $vistas[$clave] = true;
            $lista[] = $n;
        }

        return $lista;
    }

    private function mac(): ?string
    {
        $ip = $this->h('IPADDR');
        foreach ($this->interfaces() as $n) {
            if ($ip && ($n['IPADDRESS'] ?? null) === $ip && ! empty($n['MACADDR'])) {
                return mb_strtoupper($n['MACADDR']);
            }
        }
        foreach ($this->interfaces() as $n) {
            if (! empty($n['MACADDR']) && ! empty($n['IPADDRESS'])) {
                return mb_strtoupper($n['MACADDR']);
            }
        }

        return null;
    }

    private function conexion(): ?string
    {
        $cable = $wifi = false;
        foreach ($this->interfaces() as $n) {
            if (empty($n['IPADDRESS']) || mb_strtoupper((string) ($n['STATUS'] ?? 'UP')) === 'DOWN') {
                continue;
            }
            $texto = mb_strtoupper(($n['TYPE'] ?? '') . ' ' . ($n['DESCRIPTION'] ?? ''));
            if (preg_match('/WIFI|WI-FI|WIRELESS|802\.11|WLAN/', $texto)) {
                $wifi = true;
            } else {
                $cable = true;
            }
        }

        return match (true) {
            $cable && $wifi => 'AMBAS',
            $cable          => 'CABLEADA',
            $wifi           => 'WIFI',
            default         => null,
        };
    }

    // ── Componentes ──────────────────────────────────────────────────

    /** [['tipo' => 'MEMORIA', 'datos' => [etiqueta => valor]], …] */
    public function componentes(): array
    {
        $c = [];
        $agregar = function (string $tipo, array $datos) use (&$c) {
            $datos = array_filter($datos, fn ($v) => $v !== null && $v !== '');
            if ($datos) {
                $c[] = ['tipo' => $tipo, 'datos' => $datos];
            }
        };

        foreach ($this->filas('cpus') as $f) {
            $agregar('CPU', [
                'Modelo'     => isset($f['TYPE']) ? $this->limpiarCpu($f['TYPE']) : null,
                'Fabricante' => $this->v($f, 'MANUFACTURER'),
                'Núcleos'    => $this->v($f, 'CORES'),
                'Hilos'      => $this->v($f, 'LOGICAL_CPUS'),
                'Velocidad'  => ($f['SPEED'] ?? 0) ? round($f['SPEED'] / 1000, 2) . ' GHz' : null,
                'Socket'     => $this->v($f, 'SOCKET'),
            ]);
        }
        foreach ($this->filas('memories') as $f) {
            $mb = (int) ($f['CAPACITY'] ?? 0);
            $agregar('MEMORIA', [
                'Ranura'    => $this->v($f, 'CAPTION') ?? $this->v($f, 'DESCRIPTION'),
                'Capacidad' => $mb > 0 ? round($mb / 1024, 1) . ' GB' : 'Vacía',
                'Tipo'      => $mb > 0 ? $this->v($f, 'TYPE') : null,
                'Velocidad' => $mb > 0 && ($f['SPEED'] ?? null) ? preg_replace('/\s*MHz$/i', '', (string) $f['SPEED']) . ' MHz' : null,
                'Serie'     => $mb > 0 ? $this->v($f, 'SERIALNUMBER') : null,
            ]);
        }
        foreach ($this->discos() as $d) {
            $agregar('DISCO', [
                'Modelo'    => $d['modelo'],
                'Tipo'      => ['NVME' => 'SSD NVMe', 'SSD' => 'SSD'][$d['tipo']] ?? null,
                'Capacidad' => $this->tamano($d['mb']),
                'Serie'     => $d['serie'],
                'Firmware'  => $d['firmware'],
            ]);
        }
        foreach ($this->filas('drives') as $f) {
            $total = (int) ($f['TOTAL'] ?? 0);
            if ($total <= 0 || ! preg_match('/HARD|FIXED|LOCAL/i', (string) ($f['TYPE'] ?? 'Hard Drive'))) {
                continue;
            }
            $libre = (int) ($f['FREE'] ?? 0);
            $agregar('VOLUMEN', [
                'Unidad'          => $this->v($f, 'LETTER') ?? $this->v($f, 'VOLUMN'),
                'Sistema de archivos' => $this->v($f, 'FILESYSTEM'),
                'Total'           => $this->tamano($total),
                'Libre'           => $this->tamano($libre),
                'Uso'             => round(($total - $libre) / $total * 100) . ' %',
            ]);
        }
        foreach ($this->filas('videos') as $f) {
            $agregar('VIDEO', [
                'Nombre'     => $this->v($f, 'NAME'),
                'Chipset'    => $this->v($f, 'CHIPSET'),
                'Memoria'    => ($f['MEMORY'] ?? 0) ? $f['MEMORY'] . ' MB' : null,
                'Resolución' => $this->v($f, 'RESOLUTION'),
            ]);
        }
        foreach ($this->interfaces() as $f) {
            $agregar('RED', [
                'Interfaz'  => $this->v($f, 'DESCRIPTION'),
                'Tipo'      => $this->v($f, 'TYPE'),
                'MAC'       => isset($f['MACADDR']) ? mb_strtoupper($f['MACADDR']) : null,
                'IP'        => $this->v($f, 'IPADDRESS'),
                'Máscara'   => $this->v($f, 'IPMASK'),
                'Puerta de enlace' => $this->v($f, 'IPGATEWAY'),
                'Velocidad' => $this->v($f, 'SPEED'),
                'Estado'    => $this->v($f, 'STATUS'),
            ]);
        }
        foreach ($this->filas('monitors') as $f) {
            $agregar('MONITOR', [
                'Fabricante'  => $this->v($f, 'MANUFACTURER'),
                'Modelo'      => $this->v($f, 'CAPTION'),
                'Descripción' => $this->v($f, 'DESCRIPTION'),
                'Serie'       => $this->v($f, 'SERIAL'),
            ]);
        }
        foreach ($this->filas('inputs') as $f) {
            $agregar('ENTRADA', [
                'Tipo'        => $this->v($f, 'TYPE'),
                'Descripción' => $this->v($f, 'CAPTION') ?? $this->v($f, 'DESCRIPTION'),
                'Fabricante'  => $this->v($f, 'MANUFACTURER'),
                'Conexión'    => $this->v($f, 'INTERFACE'),
            ]);
        }
        foreach ($this->filas('printers') as $f) {
            if (preg_match(self::IMPRESORA_VIRTUAL, ($f['NAME'] ?? '') . ' ' . ($f['DRIVER'] ?? ''))) {
                continue;
            }
            $agregar('IMPRESORA', [
                'Nombre' => $this->v($f, 'NAME'),
                'Driver' => $this->v($f, 'DRIVER'),
                'Puerto' => $this->v($f, 'PORT'),
                'En red' => isset($f['NETWORK']) ? ((int) $f['NETWORK'] ? 'Sí' : 'No') : null,
            ]);
        }
        foreach ($this->filas('sounds') as $f) {
            $agregar('SONIDO', ['Nombre' => $this->v($f, 'NAME'), 'Fabricante' => $this->v($f, 'MANUFACTURER')]);
        }

        // El resto se guarda tal cual (sin IDs), para no perder nada de lo que manda el agente.
        $genericos = ['controllers' => 'CONTROLADOR', 'slots' => 'RANURA', 'ports' => 'PUERTO', 'batteries' => 'BATERIA',
            'usbdevices' => 'USB', 'modems' => 'MODEM', 'virtualmachines' => 'VIRTUAL', 'sim' => 'SIM'];
        foreach ($genericos as $tabla => $tipo) {
            foreach ($this->filas($tabla) as $f) {
                unset($f['ID'], $f['HARDWARE_ID']);
                $datos = [];
                foreach ($f as $col => $valor) {
                    $valor = $this->v($f, $col);
                    // Sin repetir el mismo texto en varias columnas (Name = Caption = Description).
                    if ($valor !== null && ! in_array($valor, $datos, true)) {
                        $datos[ucfirst(mb_strtolower(str_replace('_', ' ', $col)))] = $valor;
                    }
                }
                $agregar($tipo, $datos);
            }
        }

        return $this->agruparRepetidos($c);
    }

    /** Filas idénticas del mismo tipo (5 teclados iguales, 6 puertos USB) van una vez con su cantidad. */
    private function agruparRepetidos(array $componentes): array
    {
        $grupos = [];
        foreach ($componentes as $c) {
            $clave = $c['tipo'] . json_encode($c['datos']);
            if (isset($grupos[$clave])) {
                $grupos[$clave]['cantidad']++;
            } else {
                $grupos[$clave] = $c + ['cantidad' => 1];
            }
        }

        return array_values(array_map(function ($g) {
            if ($g['cantidad'] > 1) {
                $g['datos']['Cantidad'] = (string) $g['cantidad'];
            }
            unset($g['cantidad']);

            return $g;
        }, $grupos));
    }

    public function totalSoftware(): int
    {
        return count($this->software);
    }

    // ── Utilidades ───────────────────────────────────────────────────

    private function h(string $columna): mixed
    {
        $valor = $this->hardware[$columna] ?? null;

        return is_string($valor) ? trim($valor) : $valor;
    }

    private function filas(string $tabla): array
    {
        return array_values(array_filter((array) ($this->tablas[$tabla] ?? []), 'is_array'));
    }

    private function primera(string $tabla): array
    {
        return $this->filas($tabla)[0] ?? [];
    }

    private function v(array $fila, string $columna): ?string
    {
        $valor = $fila[$columna] ?? null;
        $valor = is_scalar($valor) ? trim((string) $valor) : '';

        return $valor === '' || in_array(mb_strtoupper($valor), self::DESCONOCIDOS, true) ? null : $valor;
    }

    private function texto(mixed $valor, int $max): ?string
    {
        $valor = is_scalar($valor) ? trim((string) $valor) : '';

        return $valor === '' ? null : mb_substr($valor, 0, $max);
    }

    private function fecha(mixed $valor): ?Carbon
    {
        if (! $valor || str_starts_with((string) $valor, '0000')) {
            return null;
        }

        try {
            return Carbon::parse($valor);
        } catch (\Throwable) {
            return null;
        }
    }
}
