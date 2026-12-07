<?php

namespace App\Services\Ocs;

/**
 * De dónde lee GAPTI los inventarios de OCS. Las dos fuentes devuelven lo
 * mismo, para que el resto de la integración no dependa de la versión de OCS:
 *
 *   ['hardware' => [fila], 'tablas' => ['bios' => [filas], 'memories' => [...], …],
 *    'software' => [filas con NAME, PUBLISHER, VERSION…]]
 *
 * Las columnas van como en la base de OCS (en mayúsculas, salvo fields_N).
 */
interface FuenteOcs
{
    /** IDs de equipos con inventario nuevo desde ese instante (unix); null = todos. */
    public function idsDesde(?int $desdeUnix): array;

    /** Inventario completo de un equipo, o null si ya no existe en OCS. */
    public function equipo(int $ocsId): ?array;

    /** Nombre corto de la fuente para mostrar ("API de OCS", "Base de OCS"). */
    public function nombre(): string;
}
