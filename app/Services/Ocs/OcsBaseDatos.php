<?php

namespace App\Services\Ocs;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Lectura directa de la base de OCS 2.x (solo SELECT). Arma lo mismo que la
 * API: hardware, una lista de filas por tabla y el software con sus nombres.
 */
class OcsBaseDatos implements FuenteOcs
{
    /** Tablas por equipo (columna HARDWARE_ID) que se leen. */
    public const TABLAS = [
        'accountinfo', 'bios', 'cpus', 'memories', 'storages', 'drives', 'networks',
        'videos', 'monitors', 'inputs', 'printers', 'sounds', 'controllers',
        'slots', 'ports', 'batteries', 'modems', 'usbdevices', 'virtualmachines', 'sim',
    ];

    public function __construct(private readonly string $conexion = 'ocs') {}

    public function nombre(): string
    {
        return 'Base de OCS';
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->conexion);
    }

    public function idsDesde(?int $desdeUnix): array
    {
        return $this->db()->table('hardware')
            ->when($desdeUnix !== null, fn ($q) => $q->whereRaw('LASTDATE > FROM_UNIXTIME(?)', [$desdeUnix]))
            ->orderBy('ID')
            ->pluck('ID')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function equipo(int $ocsId): ?array
    {
        $hardware = $this->db()->table('hardware')->where('ID', $ocsId)->first();
        if (! $hardware) {
            return null;
        }

        $esquema = $this->db()->getSchemaBuilder();
        $tablas  = [];
        foreach (self::TABLAS as $tabla) {
            if ($esquema->hasTable($tabla)) {
                $tablas[$tabla] = $this->db()->table($tabla)->where('HARDWARE_ID', $ocsId)->get()
                    ->map(fn ($f) => (array) $f)->all();
            }
        }

        $software = $esquema->hasTable('software')
            ? $this->db()->table('software as s')
                ->leftJoin('software_name as n', 's.NAME_ID', '=', 'n.ID')
                ->leftJoin('software_publisher as p', 's.PUBLISHER_ID', '=', 'p.ID')
                ->leftJoin('software_version as v', 's.VERSION_ID', '=', 'v.ID')
                ->where('s.HARDWARE_ID', $ocsId)
                ->get(['s.ID', 's.HARDWARE_ID', 'n.NAME', 'p.PUBLISHER', 'v.VERSION', 's.FOLDER', 's.INSTALLDATE', 's.BITSWIDTH', 's.GUID'])
                ->map(fn ($f) => (array) $f)->all()
            : [];

        return ['hardware' => (array) $hardware, 'tablas' => $tablas, 'software' => $software];
    }
}
