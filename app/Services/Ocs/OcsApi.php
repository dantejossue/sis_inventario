<?php

namespace App\Services\Ocs;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * API REST oficial de OCS Inventory 2.x (/ocsapi/v1), solo lectura. Rutas
 * verificadas en Api/Ocsinventory/Restapi (rama master, 2026-12-07):
 *
 * - GET computers/listID              → [{"ID": 1}, …]
 * - GET computers/lastupdate/{unix}   → [{"ID": 1}, …] (LASTDATE > FROM_UNIXTIME)
 * - GET computer/{id}                 → {"1": {"hardware": {fila}, "<tabla>": [filas], "": [software]}}
 *
 * La API no tiene autenticación propia: la protege el proxy (basic auth).
 */
class OcsApi implements FuenteOcs
{
    public function __construct(
        private readonly string $url,
        private readonly ?string $usuario = null,
        private readonly ?string $clave = null,
        private readonly int $timeout = 15,
    ) {}

    public function nombre(): string
    {
        return 'API de OCS';
    }

    public function idsDesde(?int $desdeUnix): array
    {
        // lastupdate/0 significa "últimas 24 h" en OCS; para "todo" se usa listID.
        $filas = $desdeUnix === null
            ? $this->get('v1/computers/listID')
            : $this->get('v1/computers/lastupdate/' . max(1, $desdeUnix));

        return collect(is_array($filas) ? $filas : [])
            ->map(fn ($f) => (int) ($f['ID'] ?? $f['id'] ?? 0))
            ->filter()
            ->values()
            ->all();
    }

    public function equipo(int $ocsId): ?array
    {
        $json = $this->get("v1/computer/{$ocsId}", permitir404: true);
        if (! is_array($json) || $json === []) {
            return null;
        }

        $datos = $json[(string) $ocsId] ?? reset($json);
        if (! is_array($datos) || empty($datos['hardware'])) {
            return null;
        }

        $hardware = $datos['hardware'];
        $software = $datos[''] ?? [];
        unset($datos['hardware'], $datos['']);

        return [
            'hardware' => is_array($hardware) && array_is_list($hardware) ? ($hardware[0] ?? []) : (array) $hardware,
            'tablas'   => array_map(fn ($filas) => is_array($filas) ? array_values($filas) : [], $datos),
            'software' => is_array($software) ? array_values($software) : [],
        ];
    }

    private function get(string $ruta, bool $permitir404 = false): mixed
    {
        if (trim($this->url) === '') {
            throw new RuntimeException('Falta OCS_API_URL en la configuración del servidor (por ejemplo https://ocs.ejemplo/ocsapi).');
        }

        try {
            $respuesta = $this->cliente()->get(rtrim($this->url, '/') . '/' . $ruta);
        } catch (ConnectionException $e) {
            throw new RuntimeException('No se pudo conectar con la API de OCS: ' . $e->getMessage(), previous: $e);
        }

        if ($permitir404 && $respuesta->status() === 404) {
            return null;
        }
        if ($respuesta->status() === 401 || $respuesta->status() === 403) {
            throw new RuntimeException("La API de OCS rechazó el acceso (HTTP {$respuesta->status()}): revisa usuario, clave y la IP permitida en el proxy.");
        }
        if (! $respuesta->successful()) {
            throw new RuntimeException("La API de OCS respondió HTTP {$respuesta->status()} en {$ruta}.");
        }

        return $respuesta->json();
    }

    private function cliente(): PendingRequest
    {
        $cliente = Http::acceptJson()->timeout($this->timeout)->retry(2, 500, throw: false);

        return $this->usuario ? $cliente->withBasicAuth($this->usuario, (string) $this->clave) : $cliente;
    }
}
