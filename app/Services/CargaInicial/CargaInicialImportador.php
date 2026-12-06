<?php

namespace App\Services\CargaInicial;

use App\Services\CargaInicial\HojasCargaInicial as H;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;
use Throwable;

/**
 * Carga el Excel de carga inicial (ver HojasCargaInicial) en una sola
 * transacción: si hay un solo error no queda nada cargado. En modo prueba
 * (dry-run) hace exactamente lo mismo y al final deshace todo, así el reporte
 * es el de una carga real.
 *
 * Nunca borra: lo que no está en el Excel no se toca.
 */
class CargaInicialImportador
{
    /** @var list<array{hoja: string, fila: int, mensaje: string}> */
    private array $errores = [];

    /** @var list<array{hoja: string, fila: int, mensaje: string}> */
    private array $avisos = [];

    /** @var array<string, array{creados: int, actualizados: int, sin_cambios: int}> */
    private array $conteo = [];

    /** clave(nombre) => id; incluye los nombres anteriores de lo que se renombra. */
    private array $sedes = [];
    private array $sedesAntes = [];
    private array $dependencias = [];
    private array $dependenciasAntes = [];

    /** "id_sede|id_dependencia" => id_sede_dependencia */
    private array $sedeDependencia = [];

    /** id_sede => [clave(ruta) => id_ubicacion], con las rutas de antes y las nuevas */
    private array $rutas = [];

    /**
     * @return array{errores: list<array>, avisos: list<array>, conteo: array, aplicado: bool}
     */
    public function importar(string $archivo, bool $soloProbar = false, bool $ignorarOrigen = false): array
    {
        if (! is_file($archivo)) {
            throw new RuntimeException("No existe el archivo {$archivo}.");
        }

        $libro = IOFactory::load($archivo);
        $hojas = [];
        foreach (H::ORDEN as $nombre) {
            $hoja = $libro->getSheetByName($nombre);
            $hojas[$nombre] = $hoja ? $this->leerHoja($nombre, $hoja->toArray(null, true, false, false)) : null;
            $this->conteo[$nombre] = ['creados' => 0, 'actualizados' => 0, 'sin_cambios' => 0, 'unidos' => 0];
        }

        // Los ID solo valen en la base donde se generó el Excel: en otra
        // actualizarían registros equivocados.
        $origen = $libro->getProperties()->getCustomPropertyValue(H::PROPIEDAD_ORIGEN);
        $traeIds = collect($hojas)->flatten(1)->contains(fn ($f) => is_array($f) && trim((string) ($f['ID'] ?? '')) !== '');
        if (! $ignorarOrigen && $origen !== null && $origen !== H::origen() && $traeIds) {
            $this->error('Excel', 0, "Este Excel se generó en otra base de datos ({$origen}) y aquí es " . H::origen()
                . '. Sus ID no valen aquí: genera la plantilla en este servidor (php artisan carga-inicial:plantilla) y pasa a ella tus cambios.');

            return ['errores' => $this->errores, 'avisos' => [], 'conteo' => $this->conteo, 'aplicado' => false];
        }

        DB::beginTransaction();
        try {
            $this->cargarSedes($hojas[H::SEDES] ?? []);
            $this->cargarDependencias($hojas[H::DEPENDENCIAS] ?? []);
            $this->cargarSedeDependencia($hojas[H::SEDE_DEPENDENCIA] ?? []);
            $this->cargarUbicaciones($hojas[H::UBICACIONES] ?? []);
            $this->cargarColaboradores($hojas[H::COLABORADORES] ?? []);
            $this->validarArbolUbicaciones();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $aplicar = ! $soloProbar && $this->errores === [];
        $aplicar ? DB::commit() : DB::rollBack();

        return ['errores' => $this->errores, 'avisos' => $this->avisos, 'conteo' => $this->conteo, 'aplicado' => $aplicar];
    }

    // --- Lectura -----------------------------------------------------------

    /** @return list<array<string, mixed>> filas con '_fila' = número de fila en Excel */
    private function leerHoja(string $nombre, array $celdas): array
    {
        $cabecera = array_map(fn ($c) => H::nombreColumna(trim((string) $c)), $celdas[0] ?? []);
        $faltan = array_diff(array_map([H::class, 'nombreColumna'], H::COLUMNAS[$nombre]), $cabecera, H::SOLO_LECTURA, H::OPCIONALES);
        if ($faltan !== []) {
            $this->error($nombre, 1, 'Faltan las columnas: ' . implode(', ', $faltan) . '.');

            return [];
        }

        $filas = [];
        foreach (array_slice($celdas, 1) as $i => $celda) {
            $fila = ['_fila' => $i + 2];
            $vacia = true;
            foreach ($cabecera as $j => $columna) {
                if ($columna === '' || in_array($columna, H::SOLO_LECTURA, true)) {
                    continue;
                }
                $valor = $celda[$j] ?? null;
                $fila[$columna] = $valor;
                if ($valor !== null && trim((string) $valor) !== '') {
                    $vacia = false;
                }
            }
            if (! $vacia) {
                $filas[] = $fila;
            }
        }

        return $filas;
    }

    // --- Sedes -------------------------------------------------------------

    private function cargarSedes(array $filas): void
    {
        foreach (DB::table('sedes')->get() as $s) {
            $this->sedesAntes[H::clave($s->nombre_sede)] = $s->id_sede;
        }
        $this->sedes = $this->sedesAntes;
        $vistos = [];

        foreach ($filas as $f) {
            $n = $f['_fila'];
            $nombre = H::limpiar($f['NOMBRE']);
            $codigo = H::limpiar($f['CÓDIGO SIGA']);
            $estado = $this->estado(H::SEDES, $n, $f['ESTADO']);
            if ($nombre === null) {
                $this->error(H::SEDES, $n, 'Falta el NOMBRE.');
                continue;
            }
            if (! $this->unicoEnHoja($vistos, H::SEDES, $n, H::clave($nombre), "La sede \"{$nombre}\"")) {
                continue;
            }
            if ($codigo !== null && ! preg_match('/^\d+-\d+$/', $codigo)) {
                $this->error(H::SEDES, $n, "CÓDIGO SIGA \"{$codigo}\" no válido: es SEDE-PLIEGO, por ejemplo 1-547.");
                continue;
            }

            $id = $this->idDeFila(H::SEDES, $n, $f['ID'], 'sedes', 'id_sede')
                ?? $this->sedesAntes[H::clave($nombre)] ?? null;
            if ($id === false || $estado === null) {
                continue;
            }

            $otro = DB::table('sedes')->where('codigo_siga_sede', $codigo)->when($id, fn ($q) => $q->where('id_sede', '!=', $id))->value('nombre_sede');
            if ($codigo !== null && $otro !== null) {
                $this->error(H::SEDES, $n, "El CÓDIGO SIGA {$codigo} ya lo tiene la sede \"{$otro}\".");
                continue;
            }

            $id = $this->guardar(H::SEDES, 'sedes', 'id_sede', $id, [
                'nombre_sede' => $nombre, 'ubicacion' => H::limpiar($f['DIRECCIÓN']),
                'codigo_siga_sede' => $codigo, 'estado' => $estado,
            ], $n);
            if ($id !== null) {
                $this->sedes[H::clave($nombre)] = $id;
            }
        }
    }

    // --- Dependencias ------------------------------------------------------

    private function cargarDependencias(array $filas): void
    {
        foreach (DB::table('dependencias')->get() as $d) {
            $this->dependenciasAntes[H::clave($d->nombre_dependencia)] = $d->id_dependencia;
        }
        $this->dependencias = $this->dependenciasAntes;
        $vistos = [];

        foreach ($filas as $f) {
            $n = $f['_fila'];
            $nombre = H::limpiar($f['NOMBRE']);
            $estado = $this->estado(H::DEPENDENCIAS, $n, $f['ESTADO']);
            if ($nombre === null) {
                $this->error(H::DEPENDENCIAS, $n, 'Falta el NOMBRE.');
                continue;
            }
            if (! $this->unicoEnHoja($vistos, H::DEPENDENCIAS, $n, H::clave($nombre), "La dependencia \"{$nombre}\"")) {
                continue;
            }
            $id = $this->idDeFila(H::DEPENDENCIAS, $n, $f['ID'], 'dependencias', 'id_dependencia')
                ?? $this->dependenciasAntes[H::clave($nombre)] ?? null;
            if ($id === false || $estado === null) {
                continue;
            }

            $id = $this->guardar(H::DEPENDENCIAS, 'dependencias', 'id_dependencia', $id, [
                'nombre_dependencia' => $nombre, 'descripcion' => H::limpiar($f['DESCRIPCIÓN']), 'estado' => $estado,
            ], $n);
            if ($id !== null) {
                $this->dependencias[H::clave($nombre)] = $id;
            }
        }
    }

    // --- Dependencias por sede ---------------------------------------------

    private function cargarSedeDependencia(array $filas): void
    {
        foreach (DB::table('sede_dependencia')->get() as $sd) {
            $this->sedeDependencia["{$sd->id_sede}|{$sd->id_dependencia}"] = $sd->id_sede_dependencia;
        }
        $vistos = [];

        foreach ($filas as $f) {
            $n = $f['_fila'];
            $idSede = $this->sede(H::SEDE_DEPENDENCIA, $n, $f['SEDE'], true);
            $idDep = $this->dependencia(H::SEDE_DEPENDENCIA, $n, $f['DEPENDENCIA'], true);
            $estado = $this->estado(H::SEDE_DEPENDENCIA, $n, $f['ESTADO']);
            if ($idSede === null || $idDep === null || $estado === null) {
                continue;
            }
            $clave = "{$idSede}|{$idDep}";
            if (! $this->unicoEnHoja($vistos, H::SEDE_DEPENDENCIA, $n, $clave, 'Esa dependencia en esa sede')) {
                continue;
            }
            $id = $this->idDeFila(H::SEDE_DEPENDENCIA, $n, $f['ID'], 'sede_dependencia', 'id_sede_dependencia')
                ?? $this->sedeDependencia[$clave] ?? null;
            if ($id === false) {
                continue;
            }

            $id = $this->guardar(H::SEDE_DEPENDENCIA, 'sede_dependencia', 'id_sede_dependencia', $id, [
                'id_sede' => $idSede, 'id_dependencia' => $idDep, 'estado' => $estado,
            ], $n);
            if ($id !== null) {
                $this->sedeDependencia[$clave] = $id;
            }
        }
    }

    // --- Ubicaciones -------------------------------------------------------

    private function cargarUbicaciones(array $filas): void
    {
        $this->indexarRutas();
        $vistos = [];

        // Las copias que se unen a otra no se cargan como ubicación: se procesan al final.
        $uniones = [];
        $filas = array_values(array_filter($filas, function ($f) use (&$uniones) {
            if (trim((string) ($f['UNIR A (ID)'] ?? '')) === '') {
                return true;
            }
            $uniones[] = $f;

            return false;
        }));

        // Padres antes que hijos: por cantidad de niveles de la ruta superior (sin la sede).
        usort($filas, fn ($a, $b) => [count($this->superior($a)[0]), $a['_fila']]
            <=> [count($this->superior($b)[0]), $b['_fila']]);

        foreach ($filas as $f) {
            $n = $f['_fila'];
            $nombre = H::limpiar($f['NOMBRE']);
            $tipo = H::clave($f['TIPO']);
            $codigoSiga = H::limpiar($f['CÓDIGO SIGA']);
            $estado = $this->estado(H::UBICACIONES, $n, $f['ESTADO']);
            $idSede = $this->sede(H::UBICACIONES, $n, $f['SEDE'], true);

            if ($nombre === null) {
                $this->error(H::UBICACIONES, $n, 'Falta el NOMBRE.');
                continue;
            }
            if (H::limpiar($f['TIPO']) === null) {
                $this->error(H::UBICACIONES, $n, 'Falta el TIPO.');
                continue;
            }
            if (! in_array($tipo, H::TIPOS_UBICACION, true)) {
                $this->error(H::UBICACIONES, $n, "TIPO \"{$f['TIPO']}\" no válido. Usa: " . implode(', ', H::TIPOS_UBICACION) . '.');
                continue;
            }
            if ($codigoSiga !== null && ! preg_match('/^\d+-\d+$/', $codigoSiga)) {
                $this->error(H::UBICACIONES, $n, "CÓDIGO SIGA \"{$codigoSiga}\" no válido: es TIPO-COD, por ejemplo 204-102.");
                continue;
            }
            if ($idSede === null || $estado === null) {
                continue;
            }

            [$partesPadre, $sedeDeLaRuta] = $this->superior($f);
            if ($sedeDeLaRuta !== null && $sedeDeLaRuta !== $idSede) {
                $this->error(H::UBICACIONES, $n, 'La UBICACIÓN SUPERIOR "' . H::limpiar($f['UBICACIÓN SUPERIOR'])
                    . "\" es de otra sede: la superior debe estar en la sede {$f['SEDE']}.");
                continue;
            }
            $idPadre = null;
            if ($partesPadre !== []) {
                $idPadre = $this->rutas[$idSede][H::clave(implode('|', $partesPadre))] ?? null;
                if ($idPadre === null) {
                    $this->error(H::UBICACIONES, $n, 'No existe la UBICACIÓN SUPERIOR "' . implode(H::SEPARADOR_RUTA, $partesPadre)
                        . "\" en la sede {$f['SEDE']}. Debe estar en esta hoja o ya en GAPTI, en la misma sede.");
                    continue;
                }
            }

            $rutaNueva = array_merge($partesPadre, [$nombre]);
            $claveRuta = H::clave(implode('|', $rutaNueva));
            if (! $this->unicoEnHoja($vistos, H::UBICACIONES, $n, "{$idSede}|{$claveRuta}", "La ubicación \"{$nombre}\" en esa sede y con esa superior")) {
                continue;
            }

            $id = $this->idDeFila(H::UBICACIONES, $n, $f['ID'], 'ubicaciones', 'id_ubicacion')
                ?? $this->rutas[$idSede][$claveRuta] ?? null;
            if ($id === false) {
                continue;
            }
            if ($id !== null && $idPadre !== null && $this->esDescendiente($idPadre, $id)) {
                $this->error(H::UBICACIONES, $n, "\"{$nombre}\" no puede quedar dentro de sí misma o de una ubicación que está debajo de ella.");
                continue;
            }

            if ($id !== null) {
                $antes = DB::table('ubicaciones')->where('id_ubicacion', $id)->first();
                $bienes = DB::table('activo')->whereNull('deleted_at')->where('id_ubicacion_actual', $id)->count();
                if ($bienes > 0 && (int) $antes->id_sede !== $idSede) {
                    $this->aviso(H::UBICACIONES, $n, "\"{$nombre}\" cambia de sede y tiene " . ($bienes === 1 ? '1 bien: pasa' : "{$bienes} bienes: pasan") . " con ella a la sede {$f['SEDE']}.");
                }
            }

            $id = $this->guardar(H::UBICACIONES, 'ubicaciones', 'id_ubicacion', $id, [
                'id_sede' => $idSede, 'id_ubicacion_padre' => $idPadre, 'nombre' => $nombre, 'tipo' => $tipo,
                'codigo' => H::limpiar($f['CÓDIGO']), 'codigo_siga' => $codigoSiga,
                'descripcion' => H::limpiar($f['DESCRIPCIÓN']), 'estado' => $estado,
            ], $n);
            if ($id !== null) {
                $this->rutas[$idSede][$claveRuta] = $id;
            }
        }

        $this->unirCopias($uniones);
    }

    /**
     * Cada fila con UNIR A (ID) es una copia de otra ubicación (el mismo
     * ambiente cargado dos veces): sus bienes y referencias pasan a la que se
     * conserva y la copia se elimina. Si su código SIGA es otro, queda como
     * alias resuelto para que siga:sync lo siga reconociendo.
     */
    private function unirCopias(array $uniones): void
    {
        $copias = [];
        foreach ($uniones as $f) {
            $copias[(int) $f['ID']] = (int) trim((string) $f['UNIR A (ID)']);
        }

        foreach ($uniones as $f) {
            $n = $f['_fila'];
            $idCopia = $this->idDeFila(H::UBICACIONES, $n, $f['ID'], 'ubicaciones', 'id_ubicacion');
            $destino = trim((string) $f['UNIR A (ID)']);
            if ($idCopia === null) {
                $this->error(H::UBICACIONES, $n, 'UNIR A (ID) solo sirve en filas con ID (una ubicación que ya existe).');
                continue;
            }
            if ($idCopia === false) {
                continue;
            }
            if (! ctype_digit($destino) || ! DB::table('ubicaciones')->where('id_ubicacion', (int) $destino)->exists()) {
                $this->error(H::UBICACIONES, $n, "UNIR A (ID) {$destino} no existe en GAPTI.");
                continue;
            }
            $idDestino = (int) $destino;
            if ($idDestino === $idCopia) {
                $this->error(H::UBICACIONES, $n, 'Una ubicación no se puede unir a sí misma.');
                continue;
            }
            if (isset($copias[$idDestino])) {
                $this->error(H::UBICACIONES, $n, "La ubicación {$idDestino} también se une a otra: une las dos directo a la que se conserva.");
                continue;
            }
            if (DB::table('ubicaciones')->where('id_ubicacion_padre', $idCopia)->exists()) {
                $this->error(H::UBICACIONES, $n, "La ubicación {$idCopia} tiene sububicaciones: muévelas antes de unirla.");
                continue;
            }
            $movimientos = DB::table('detalle_movimiento_activo')
                ->where(fn ($q) => $q->where('id_ubicacion_origen', $idCopia)->orWhere('id_ubicacion_destino', $idCopia))
                ->count();
            if ($movimientos > 0) {
                $this->error(H::UBICACIONES, $n, "La ubicación {$idCopia} aparece en {$movimientos} movimientos: no se une para no cambiar el historial.");
                continue;
            }

            $copia = DB::table('ubicaciones')->where('id_ubicacion', $idCopia)->first();
            $codigoDestino = DB::table('ubicaciones')->where('id_ubicacion', $idDestino)->value('codigo_siga');
            $bienes = DB::table('activo')->where('id_ubicacion_actual', $idCopia)->update(['id_ubicacion_actual' => $idDestino]);
            DB::table('siga_asset_snapshots')->where('id_ubicacion_siga', $idCopia)->update(['id_ubicacion_siga' => $idDestino]);
            DB::table('siga_pendientes')->where('tipo', 'UBICACION')->where('id_destino_resuelto', $idCopia)
                ->update(['id_destino_resuelto' => $idDestino]);
            if ($copia->codigo_siga !== null && $copia->codigo_siga !== $codigoDestino) {
                DB::table('siga_pendientes')->updateOrInsert(
                    ['tipo' => 'UBICACION', 'valor_origen' => $copia->nombre, 'contexto' => $copia->codigo_siga],
                    ['estado' => 'RESUELTO', 'id_destino_resuelto' => $idDestino, 'resuelto_en' => now(),
                        'veces_visto' => 0, 'primera_vez_en' => now(), 'ultima_vez_en' => now(), 'creado_en' => now()],
                );
            }
            DB::table('ubicaciones')->where('id_ubicacion', $idCopia)->delete();

            $this->conteo[H::UBICACIONES]['unidos']++;
            if ($bienes > 0) {
                $this->aviso(H::UBICACIONES, $n, "\"{$copia->nombre}\" (ID {$idCopia}) se une a la ID {$idDestino}: "
                    . ($bienes === 1 ? 'su bien pasa ahí.' : "sus {$bienes} bienes pasan ahí."));
            }
        }
    }

    /**
     * Partes de UBICACIÓN SUPERIOR sin la sede, y el id de la sede si la ruta
     * empieza con ella (así la trae la lista desplegable: "SEDE › PABELLÓN › PISO").
     * También se acepta la ruta sin la sede.
     *
     * @return array{0: list<string>, 1: ?int}
     */
    private function superior(array $f): array
    {
        $partes = H::partesRuta($f['UBICACIÓN SUPERIOR']);
        $primera = H::clave($partes[0] ?? '');
        $idSede = $this->sedes[$primera] ?? $this->sedesAntes[$primera] ?? null;

        return $idSede === null ? [$partes, null] : [array_slice($partes, 1), $idSede];
    }

    /** Rutas actuales de GAPTI (nombres desde la raíz de la sede) para resolver UBICACIÓN SUPERIOR. */
    private function indexarRutas(): void
    {
        $todas = DB::table('ubicaciones')->get(['id_ubicacion', 'id_sede', 'id_ubicacion_padre', 'nombre'])->keyBy('id_ubicacion');
        foreach ($todas as $u) {
            $partes = [];
            $cursor = $u;
            $guardia = 0;
            while ($cursor && $guardia++ < 50) {
                array_unshift($partes, $cursor->nombre);
                $cursor = $cursor->id_ubicacion_padre ? $todas->get($cursor->id_ubicacion_padre) : null;
            }
            $this->rutas[$u->id_sede][H::clave(implode('|', $partes))] ??= $u->id_ubicacion;
        }
    }

    private function esDescendiente(int $idPosible, int $idAncestro): bool
    {
        $cursor = $idPosible;
        $guardia = 0;
        while ($cursor !== null && $guardia++ < 50) {
            if ($cursor === $idAncestro) {
                return true;
            }
            $cursor = DB::table('ubicaciones')->where('id_ubicacion', $cursor)->value('id_ubicacion_padre');
        }

        return false;
    }

    /** Al final: cada ubicación en la misma sede que su superior, y aviso si una con bienes ya no es la última del árbol. */
    private function validarArbolUbicaciones(): void
    {
        $distintas = DB::table('ubicaciones as h')
            ->join('ubicaciones as p', 'p.id_ubicacion', '=', 'h.id_ubicacion_padre')
            ->whereColumn('h.id_sede', '!=', 'p.id_sede')
            ->get(['h.nombre as hijo', 'p.nombre as padre']);
        foreach ($distintas as $d) {
            $this->error(H::UBICACIONES, 0, "\"{$d->hijo}\" quedaría en otra sede que su superior \"{$d->padre}\": mueve también a sus sububicaciones.");
        }

        $conBienesYHijos = DB::table('ubicaciones as p')
            ->whereExists(fn ($q) => $q->from('ubicaciones as h')->whereColumn('h.id_ubicacion_padre', 'p.id_ubicacion'))
            ->whereExists(fn ($q) => $q->from('activo as a')->whereNull('a.deleted_at')->whereColumn('a.id_ubicacion_actual', 'p.id_ubicacion'))
            ->pluck('p.nombre');
        foreach ($conBienesYHijos as $nombre) {
            $this->aviso(H::UBICACIONES, 0, "\"{$nombre}\" tiene bienes y ahora tiene sububicaciones: conviene pasar esos bienes a un ambiente de abajo.");
        }
    }

    // --- Colaboradores -----------------------------------------------------

    private function cargarColaboradores(array $filas): void
    {
        $vistos = [];
        foreach ($filas as $f) {
            $n = $f['_fila'];
            $dni = $this->documento($f['DNI']);
            $paterno = H::limpiar($f['APELLIDO PATERNO']);
            $nombres = H::limpiar($f['NOMBRES']);
            $estado = $this->estado(H::COLABORADORES, $n, $f['ESTADO']);
            $condicion = $this->condicionLaboral($n, $f['CONDICIÓN LABORAL']);
            $correo = H::limpiar($f['CORREO']);

            if ($dni === null || ! preg_match('/^[0-9A-Z]{8,12}$/', $dni)) {
                $this->error(H::COLABORADORES, $n, 'DNI vacío o no válido' . ($dni ? " (\"{$dni}\")" : '') . ': 8 a 12 caracteres, solo números o letras.');
                continue;
            }
            if (! $this->unicoEnHoja($vistos, H::COLABORADORES, $n, $dni, "El DNI {$dni}")) {
                continue;
            }
            if ($paterno === null || $nombres === null) {
                $this->error(H::COLABORADORES, $n, 'Faltan el APELLIDO PATERNO o los NOMBRES.');
                continue;
            }
            if ($correo !== null && ! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                $this->error(H::COLABORADORES, $n, "CORREO \"{$correo}\" no válido.");
                continue;
            }

            $idSedeDep = $this->sedeDependenciaDeColaborador($n, $f['SEDE'], $f['DEPENDENCIA']);
            $ingreso = $this->fecha($n, 'FECHA INGRESO', $f['FECHA INGRESO']);
            $salida = $this->fecha($n, 'FECHA SALIDA', $f['FECHA SALIDA']);
            if ($estado === null || $condicion === null || $idSedeDep === false || $ingreso === false || $salida === false) {
                continue;
            }

            $id = $this->idDeFila(H::COLABORADORES, $n, $f['ID'], 'colaboradores', 'id_colaborador')
                ?? DB::table('colaboradores')->where('nro_documento', $dni)->value('id_colaborador');
            if ($id === false) {
                continue;
            }
            $otro = DB::table('colaboradores')->where('nro_documento', $dni)->when($id, fn ($q) => $q->where('id_colaborador', '!=', $id))->exists();
            if ($otro) {
                $this->error(H::COLABORADORES, $n, "El DNI {$dni} ya lo tiene otro colaborador en GAPTI.");
                continue;
            }

            $this->guardar(H::COLABORADORES, 'colaboradores', 'id_colaborador', $id, [
                'nro_documento' => $dni, 'per_apepat' => $paterno, 'per_apemat' => H::limpiar($f['APELLIDO MATERNO']),
                'per_nombre' => $nombres, 'id_sede_dependencia' => $idSedeDep, 'cargo' => H::limpiar($f['CARGO']),
                'tipo_colaborador' => $condicion, 'nro_movil' => H::limpiar($f['CELULAR']), 'per_email' => $correo,
                'fecha_ingreso' => $ingreso, 'fecha_salida' => $salida, 'estado' => $estado,
            ], $n);
        }
    }

    /** null = sin sede ni dependencia; false = error. Crea el vínculo sede-dependencia si falta. */
    private function sedeDependenciaDeColaborador(int $n, mixed $sede, mixed $dependencia): int|false|null
    {
        if (H::limpiar($sede) === null && H::limpiar($dependencia) === null) {
            return null;
        }
        if (H::limpiar($sede) === null || H::limpiar($dependencia) === null) {
            $this->error(H::COLABORADORES, $n, 'SEDE y DEPENDENCIA van juntas: completa las dos o deja las dos vacías.');

            return false;
        }
        $idSede = $this->sede(H::COLABORADORES, $n, $sede, true);
        $idDep = $this->dependencia(H::COLABORADORES, $n, $dependencia, true);
        if ($idSede === null || $idDep === null) {
            return false;
        }

        $clave = "{$idSede}|{$idDep}";
        if (! isset($this->sedeDependencia[$clave])) {
            $this->sedeDependencia[$clave] = DB::table('sede_dependencia')->insertGetId([
                'id_sede' => $idSede, 'id_dependencia' => $idDep, 'estado' => 'ACTIVO',
            ]);
            $this->conteo[H::SEDE_DEPENDENCIA]['creados']++;
            $this->aviso(H::COLABORADORES, $n, "Se agregó la dependencia \"" . H::limpiar($dependencia) . "\" a la sede \"" . H::limpiar($sede) . '".');
        }

        return $this->sedeDependencia[$clave];
    }

    // --- Ayudantes -----------------------------------------------------------

    /**
     * Inserta o actualiza solo si algo cambió. Devuelve el id o null si falló.
     */
    private function guardar(string $hoja, string $tabla, string $pk, ?int $id, array $valores, int $n): ?int
    {
        try {
            if ($id === null) {
                $id = DB::table($tabla)->insertGetId($valores);
                $this->conteo[$hoja]['creados']++;

                return $id;
            }

            $actual = (array) DB::table($tabla)->where($pk, $id)->first(array_keys($valores));
            $cambios = array_filter($valores, fn ($v, $k) => (string) $v !== (string) ($actual[$k] ?? ''), ARRAY_FILTER_USE_BOTH);
            if ($cambios === []) {
                $this->conteo[$hoja]['sin_cambios']++;
            } else {
                DB::table($tabla)->where($pk, $id)->update($cambios);
                $this->conteo[$hoja]['actualizados']++;
            }

            return $id;
        } catch (Throwable $e) {
            $this->error($hoja, $n, 'No se pudo guardar: ' . $e->getMessage());

            return null;
        }
    }

    /** null = fila nueva (sin ID); false = ID que no existe; int = ID válido. */
    private function idDeFila(string $hoja, int $n, mixed $valor, string $tabla, string $pk): int|false|null
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }
        if (! ctype_digit(trim((string) $valor)) || ! DB::table($tabla)->where($pk, (int) $valor)->exists()) {
            $this->error($hoja, $n, "El ID {$valor} no existe en GAPTI. En filas nuevas deja el ID vacío.");

            return false;
        }

        return (int) $valor;
    }

    private function sede(string $hoja, int $n, mixed $valor, bool $obligatoria): ?int
    {
        return $this->buscar($hoja, $n, $valor, $obligatoria, 'SEDE', $this->sedes, $this->sedesAntes, H::SEDES);
    }

    private function dependencia(string $hoja, int $n, mixed $valor, bool $obligatoria): ?int
    {
        return $this->buscar($hoja, $n, $valor, $obligatoria, 'DEPENDENCIA', $this->dependencias, $this->dependenciasAntes, H::DEPENDENCIAS);
    }

    /** Por nombre nuevo o, si se renombró en esta carga, por el nombre de antes. */
    private function buscar(string $hoja, int $n, mixed $valor, bool $obligatoria, string $columna, array $actuales, array $antes, string $hojaOrigen): ?int
    {
        $nombre = H::limpiar($valor);
        if ($nombre === null) {
            if ($obligatoria) {
                $this->error($hoja, $n, "Falta la {$columna}.");
            }

            return null;
        }
        $id = $actuales[H::clave($nombre)] ?? $antes[H::clave($nombre)] ?? null;
        if ($id === null) {
            $this->error($hoja, $n, "No existe la {$columna} \"{$nombre}\": agrégala en la hoja {$hojaOrigen}.");
        }

        return $id;
    }

    private function estado(string $hoja, int $n, mixed $valor): ?string
    {
        $estado = H::clave($valor);
        if (! in_array($estado, H::ESTADOS, true)) {
            $this->error($hoja, $n, 'ESTADO vacío o no válido' . ($estado !== '' ? " (\"{$valor}\")" : '') . ': ACTIVO o INACTIVO.');

            return null;
        }

        return $estado;
    }

    private function condicionLaboral(int $n, mixed $valor): ?string
    {
        foreach (H::CONDICIONES_LABORALES as $opcion) {
            if (H::clave($opcion) === H::clave($valor)) {
                return $opcion;
            }
        }
        $this->error(H::COLABORADORES, $n, 'CONDICIÓN LABORAL vacía o no válida. Usa: ' . implode(', ', H::CONDICIONES_LABORALES) . '.');

        return null;
    }

    /**
     * DNI como texto. Si Excel lo volvió número y perdió ceros de la izquierda
     * (quedan 5 a 7 dígitos), se recuperan; un número más corto no es un DNI
     * y se deja tal cual para que la validación lo rechace.
     */
    private function documento(mixed $valor): ?string
    {
        if (is_int($valor) || is_float($valor)) {
            $digitos = (string) (int) $valor;

            return strlen($digitos) >= 5 && strlen($digitos) < 8 ? str_pad($digitos, 8, '0', STR_PAD_LEFT) : $digitos;
        }
        $texto = H::limpiar($valor);

        return $texto === null ? null : strtoupper(str_replace(' ', '', $texto));
    }

    /** null = vacía; false = error; 'Y-m-d' si es válida (dd/mm/aaaa, aaaa-mm-dd o fecha de Excel). */
    private function fecha(int $n, string $columna, mixed $valor): string|false|null
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }
        try {
            if (is_int($valor) || is_float($valor)) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject($valor))->toDateString();
            }
            $texto = trim((string) $valor);
            foreach (['d/m/Y', 'Y-m-d', 'd-m-Y'] as $formato) {
                $fecha = Carbon::createFromFormat("!{$formato}", $texto);
                if ($fecha !== false && $fecha->format($formato) === $texto) {
                    return $fecha->toDateString();
                }
            }
        } catch (Throwable) {
            // Cae al error de abajo.
        }
        $this->error(H::COLABORADORES, $n, "{$columna} \"{$valor}\" no válida: usa dd/mm/aaaa.");

        return false;
    }

    private function unicoEnHoja(array &$vistos, string $hoja, int $n, string $clave, string $que): bool
    {
        if (isset($vistos[$clave])) {
            $this->error($hoja, $n, "{$que} se repite: ya está en la fila {$vistos[$clave]}.");

            return false;
        }
        $vistos[$clave] = $n;

        return true;
    }

    private function error(string $hoja, int $fila, string $mensaje): void
    {
        $this->errores[] = ['hoja' => $hoja, 'fila' => $fila, 'mensaje' => $mensaje];
    }

    private function aviso(string $hoja, int $fila, string $mensaje): void
    {
        $this->avisos[] = ['hoja' => $hoja, 'fila' => $fila, 'mensaje' => $mensaje];
    }
}
