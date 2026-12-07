<?php

namespace App\Services\CargaInicial;

use App\Services\CargaInicial\HojasCargaInicial as H;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Genera el Excel de carga inicial lleno con lo que hay hoy en GAPTI, para
 * corregir y completar en vez de escribir desde cero. Exportar y volver a
 * importar sin tocar nada no cambia nada (lo comprueba CargaInicialTest).
 */
class CargaInicialPlantilla
{
    private const FILAS_CON_LISTAS = 3000;

    /**
     * @param  array<string, list<array<string, mixed>>>  $filasExtra  hoja => filas (columna => valor) a agregar sin ID
     * @param  array<string, list<array<string, mixed>>>  $reemplazar  hoja => filas que reemplazan a las de GAPTI (propuesta armada aparte)
     * @param  bool  $sinIds  para cargar OTRA base (p. ej. producción vacía): sin ningún ID
     */
    public function generar(string $ruta, array $filasExtra = [], array $reemplazar = [], bool $sinIds = false): array
    {
        $libro = new Spreadsheet();
        $this->hojaInstrucciones($libro->getActiveSheet());

        $conteo = [];
        foreach (H::ORDEN as $nombre) {
            $hoja = $libro->createSheet();
            $hoja->setTitle($nombre);
            $filas = array_merge($reemplazar[$nombre] ?? $this->filas($nombre), $filasExtra[$nombre] ?? []);
            if ($sinIds) {
                // Los ID solo valen en esta base. Sin ID SEDE / ID DEPENDENCIA, la sede y la
                // dependencia se escriben como texto (no como fórmula) y el importador las
                // enlaza por nombre; las ubicaciones, por su ruta (UBICACIÓN SUPERIOR).
                $sinId = ['ID SEDE' => null, 'ID DEPENDENCIA' => null, 'UNIR A (ID)' => null];
                $filas = array_map(fn (array $f) => array_merge($f, ['ID' => null], array_intersect_key($sinId, $f)), $filas);
            }
            $this->escribir($hoja, $nombre, $filas);
            $conteo[$nombre] = count($filas);
        }

        $libro->getProperties()->setCustomProperty(H::PROPIEDAD_ORIGEN, H::origen());
        $libro->setActiveSheetIndex(0);
        if (! is_dir(dirname($ruta))) {
            mkdir(dirname($ruta), 0775, true);
        }
        (new Xlsx($libro))->save($ruta);

        return $conteo;
    }

    /** @return list<array<string, mixed>> */
    private function filas(string $hoja): array
    {
        return match ($hoja) {
            H::SEDES => DB::table('sedes')->orderBy('id_sede')->get()->map(fn ($s) => [
                'ID' => $s->id_sede, 'NOMBRE' => $s->nombre_sede, 'DIRECCIÓN' => $s->ubicacion,
                'CÓDIGO SIGA' => $s->codigo_siga_sede, 'ESTADO' => $s->estado,
            ])->all(),

            H::DEPENDENCIAS => DB::table('dependencias')->orderBy('nombre_dependencia')->get()->map(fn ($d) => [
                'ID' => $d->id_dependencia, 'NOMBRE' => $d->nombre_dependencia,
                'DESCRIPCIÓN' => $d->descripcion, 'ESTADO' => $d->estado,
            ])->all(),

            H::SEDE_DEPENDENCIA => DB::table('sede_dependencia as sd')
                ->join('sedes as s', 's.id_sede', '=', 'sd.id_sede')
                ->join('dependencias as d', 'd.id_dependencia', '=', 'sd.id_dependencia')
                ->orderBy('s.nombre_sede')->orderBy('d.nombre_dependencia')
                ->get(['sd.id_sede_dependencia', 'sd.id_sede', 'sd.id_dependencia', 's.nombre_sede', 'd.nombre_dependencia', 'sd.estado'])
                ->map(fn ($r) => [
                    'ID' => $r->id_sede_dependencia, 'SEDE' => $r->nombre_sede,
                    'DEPENDENCIA' => $r->nombre_dependencia, 'ESTADO' => $r->estado,
                    'ID SEDE' => $r->id_sede, 'ID DEPENDENCIA' => $r->id_dependencia,
                ])->all(),

            H::UBICACIONES => $this->filasUbicaciones(),

            H::COLABORADORES => DB::table('colaboradores as c')
                ->leftJoin('sede_dependencia as sd', 'sd.id_sede_dependencia', '=', 'c.id_sede_dependencia')
                ->leftJoin('sedes as s', 's.id_sede', '=', 'sd.id_sede')
                ->leftJoin('dependencias as d', 'd.id_dependencia', '=', 'sd.id_dependencia')
                ->orderBy('c.per_apepat')->orderBy('c.per_apemat')->orderBy('c.per_nombre')
                ->get(['c.*', 'sd.id_sede', 'sd.id_dependencia', 's.nombre_sede', 'd.nombre_dependencia'])
                ->map(fn ($c) => [
                    'ID' => $c->id_colaborador, 'DNI' => $c->nro_documento,
                    'APELLIDO PATERNO' => $c->per_apepat, 'APELLIDO MATERNO' => $c->per_apemat,
                    'NOMBRES' => $c->per_nombre, 'SEDE' => $c->nombre_sede, 'DEPENDENCIA' => $c->nombre_dependencia,
                    'CARGO' => $c->cargo, 'CONDICIÓN LABORAL' => $c->tipo_colaborador,
                    'CELULAR' => $c->nro_movil, 'CORREO' => $c->per_email,
                    'FECHA INGRESO' => $c->fecha_ingreso ? date('d/m/Y', strtotime($c->fecha_ingreso)) : null,
                    'FECHA SALIDA' => $c->fecha_salida ? date('d/m/Y', strtotime($c->fecha_salida)) : null,
                    'ESTADO' => $c->estado,
                    'ID SEDE' => $c->id_sede, 'ID DEPENDENCIA' => $c->id_dependencia,
                ])->all(),
        };
    }

    /** Ubicaciones con la ruta de su superior, padres antes que hijos. */
    private function filasUbicaciones(): array
    {
        $ubicaciones = DB::table('ubicaciones as u')
            ->join('sedes as s', 's.id_sede', '=', 'u.id_sede')
            ->get(['u.*', 's.nombre_sede'])
            ->keyBy('id_ubicacion');
        $bienes = DB::table('activo')->whereNull('deleted_at')->whereNotNull('id_ubicacion_actual')
            ->groupBy('id_ubicacion_actual')->pluck(DB::raw('count(*)'), 'id_ubicacion_actual');

        $ruta = function (?int $id) use ($ubicaciones): array {
            $partes = [];
            $guardia = 0;
            while ($id !== null && $guardia++ < 50 && ($u = $ubicaciones->get($id))) {
                array_unshift($partes, $u->nombre);
                $id = $u->id_ubicacion_padre;
            }

            return $partes;
        };

        return $ubicaciones->map(fn ($u) => [
            '_orden' => H::clave($u->nombre_sede) . '|' . H::clave(implode('|', $ruta($u->id_ubicacion))),
            'ID' => $u->id_ubicacion, 'SEDE' => $u->nombre_sede,
            // Como la trae la lista desplegable: la sede primero.
            'UBICACIÓN SUPERIOR' => $u->id_ubicacion_padre
                ? implode(H::SEPARADOR_RUTA, [$u->nombre_sede, ...$ruta($u->id_ubicacion_padre)])
                : null,
            'NOMBRE' => $u->nombre, 'TIPO' => $u->tipo, 'CÓDIGO' => $u->codigo, 'CÓDIGO SIGA' => $u->codigo_siga,
            'DESCRIPCIÓN' => $u->descripcion, 'ESTADO' => $u->estado, 'BIENES' => (int) ($bienes[$u->id_ubicacion] ?? 0),
            'ID SEDE' => $u->id_sede,
        ])->sortBy('_orden')->map(function ($f) {
            unset($f['_orden']);

            return $f;
        })->values()->all();
    }

    private function escribir(Worksheet $hoja, string $nombre, array $filas): void
    {
        $columnas = H::COLUMNAS[$nombre];
        $ultima = Coordinate::stringFromColumnIndex(count($columnas));

        foreach ($columnas as $i => $columna) {
            $hoja->setCellValue([$i + 1, 1], $columna);
        }
        $hoja->getStyle("A1:{$ultima}1")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $hoja->getStyle("A1:{$ultima}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F4E78');
        $hoja->freezePane('C2');

        // Texto: DNI, celular y códigos no deben perder ceros a la izquierda.
        foreach ($columnas as $i => $columna) {
            if (in_array(H::nombreColumna($columna), ['DNI', 'CELULAR', 'CÓDIGO', 'CÓDIGO SIGA'], true)) {
                $letra = Coordinate::stringFromColumnIndex($i + 1);
                $hoja->getStyle("{$letra}2:{$letra}" . self::FILAS_CON_LISTAS)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            }
        }

        $indice = array_flip(array_map([H::class, 'nombreColumna'], $columnas));
        foreach ($filas as $n => $fila) {
            foreach ($columnas as $i => $columna) {
                $nombreColumna = H::nombreColumna($columna);
                $valor = $fila[$nombreColumna] ?? null;
                $enlace = H::ENLACES[$nombreColumna] ?? null;

                if ($enlace !== null && isset($indice[$enlace[0]]) && ($fila[$enlace[0]] ?? null) !== null) {
                    // El nombre se lee de la hoja de origen por el ID: si allí se corrige, aquí también.
                    $celdaId = Coordinate::stringFromColumnIndex($indice[$enlace[0]] + 1) . ($n + 2);
                    $origen = "'{$enlace[1]}'!";
                    $hoja->setCellValue([$i + 1, $n + 2],
                        "=IFERROR(INDEX({$origen}\$B\$2:\$B\$3000,MATCH({$celdaId},{$origen}\$A\$2:\$A\$3000,0)),\"\")");
                } elseif ($valor !== null) {
                    $hoja->setCellValueExplicit([$i + 1, $n + 2], $valor, is_int($valor) ? 'n' : 's');
                }
            }
        }

        // RUTA COMPLETA se arma sola (sede › superior › nombre), también en filas
        // nuevas, y alimenta la lista de UBICACIÓN SUPERIOR.
        if (isset($indice['RUTA COMPLETA'])) {
            $sede = Coordinate::stringFromColumnIndex($indice['SEDE'] + 1);
            $superior = Coordinate::stringFromColumnIndex($indice['UBICACIÓN SUPERIOR'] + 1);
            $nombreCol = Coordinate::stringFromColumnIndex($indice['NOMBRE'] + 1);
            $rutaCol = $indice['RUTA COMPLETA'] + 1;
            for ($r = 2; $r <= self::FILAS_CON_LISTAS; $r++) {
                $hoja->setCellValue([$rutaCol, $r],
                    "=IF({$nombreCol}{$r}=\"\",\"\",IF({$superior}{$r}=\"\",{$sede}{$r},{$superior}{$r})&\"" . H::SEPARADOR_RUTA . "\"&{$nombreCol}{$r})");
            }
        }

        // Las columnas con el ID de los enlaces solo alimentan las fórmulas: van ocultas.
        foreach ($columnas as $i => $columna) {
            if (in_array($columna, ['ID SEDE', 'ID DEPENDENCIA'], true)) {
                $hoja->getColumnDimensionByColumn($i + 1)->setVisible(false);
            }
        }

        // Columnas que no se cargan, en gris.
        foreach ($columnas as $i => $columna) {
            if ($columna === 'ID' || in_array($columna, H::SOLO_LECTURA, true)) {
                $letra = Coordinate::stringFromColumnIndex($i + 1);
                $hoja->getStyle("{$letra}2:{$letra}" . max(2, count($filas) + 1))->getFont()->getColor()->setRGB('808080');
            }
        }

        $this->listas($hoja, $columnas);

        foreach ($columnas as $i => $columna) {
            $hoja->getColumnDimensionByColumn($i + 1)->setWidth(match (H::nombreColumna($columna)) {
                'ID', 'BIENES' => 8,
                'UNIR A (ID)' => 12,
                'ESTADO', 'DNI', 'CELULAR', 'CÓDIGO', 'CÓDIGO SIGA', 'FECHA INGRESO', 'FECHA SALIDA' => 14,
                'TIPO' => 14,
                'NOMBRE', 'UBICACIÓN SUPERIOR', 'DEPENDENCIA', 'DESCRIPCIÓN', 'OBSERVACIÓN' => 45,
                'RUTA COMPLETA' => 60,
                default => 24,
            });
        }
        $hoja->setAutoFilter("A1:{$ultima}" . max(2, count($filas) + 1));
    }

    /** Listas desplegables: estados, tipos, condición laboral y sedes/dependencias de las otras hojas. */
    private function listas(Worksheet $hoja, array $columnas): void
    {
        $fuentes = [
            'ESTADO' => '"' . implode(',', H::ESTADOS) . '"',
            'TIPO' => '"' . implode(',', H::TIPOS_UBICACION) . '"',
            'CONDICIÓN LABORAL' => '"' . implode(',', H::CONDICIONES_LABORALES) . '"',
            'SEDE' => "'" . H::SEDES . "'!\$B\$2:\$B\$500",
            'DEPENDENCIA' => "'" . H::DEPENDENCIAS . "'!\$B\$2:\$B\$2000",
        ];
        $posRuta = array_search('RUTA COMPLETA', $columnas, true);
        if ($posRuta !== false) {
            $letraRuta = Coordinate::stringFromColumnIndex($posRuta + 1);
            $fuentes['UBICACIÓN SUPERIOR'] = "'" . H::UBICACIONES . "'!\${$letraRuta}\$2:\${$letraRuta}\$" . self::FILAS_CON_LISTAS;
        }

        foreach ($columnas as $i => $columna) {
            $fuente = $fuentes[H::nombreColumna($columna)] ?? null;
            if ($fuente === null) {
                continue;
            }
            $letra = Coordinate::stringFromColumnIndex($i + 1);
            $validacion = new DataValidation();
            $validacion->setType(DataValidation::TYPE_LIST)
                ->setAllowBlank(true)
                ->setShowDropDown(true)
                ->setShowErrorMessage(true)
                ->setErrorTitle('Valor no válido')
                ->setError('Elige un valor de la lista.')
                ->setFormula1($fuente);
            $hoja->setDataValidation("{$letra}2:{$letra}" . self::FILAS_CON_LISTAS, $validacion);
        }
    }

    private function hojaInstrucciones(Worksheet $hoja): void
    {
        $hoja->setTitle('Instrucciones');
        $lineas = [
            ['Carga inicial de catálogos de GAPTI', true],
            ['Generado el ' . now()->format('d/m/Y H:i') . ' con lo que hay hoy en GAPTI.', false],
            ['', false],
            ['Cómo se usa', true],
            ['1. Corrige y completa cada hoja. Se cargan en este orden: Sedes, Dependencias, Dependencias por sede, Ubicaciones y Colaboradores.', false],
            ['2. Columna ID (gris): NO la cambies. Con ID se actualiza ese registro; en filas nuevas déjala vacía.', false],
            ['3. Sin ID, se busca por nombre (o por DNI en colaboradores): si ya existe se actualiza, si no se crea.', false],
            ['4. Nada se borra. Para dar de baja algo pon ESTADO = INACTIVO. Las filas que quites del Excel no se tocan.', false],
            ['5. Las columnas marcadas con * son obligatorias. OBSERVACIÓN y BIENES son solo informativas.', false],
            ['6. Los nombres de SEDE y DEPENDENCIA de las otras hojas se leen solos de las hojas Sedes y Dependencias: corrige el nombre allí y se actualiza en todas.', false],
            ['   En filas nuevas, o para cambiar a otra sede o dependencia, elígela de la lista.', false],
            ['7. Este Excel solo sirve para la base de datos donde se generó (' . H::origen() . '): los ID son de esa base. En otro servidor, genera allí la plantilla.', false],
            ['', false],
            ['Ubicaciones', true],
            ['- Se arman en árbol dentro de cada sede: Pabellón › Piso › Ambiente.', false],
            ['- Una fila por cada nivel. En NOMBRE va solo el nombre de ese nivel (PISO 01, no la ruta).', false],
            ['- UBICACIÓN SUPERIOR: elígela de la lista; son las RUTAS COMPLETAS de la hoja. Vacía = cuelga directo de la sede.', false],
            ['- RUTA COMPLETA (gris) se arma sola: primero crea la fila del nivel de arriba y su ruta aparecerá en la lista para el de abajo.', false],
            ['  Ejemplo:  HUALCARA | (vacía) | EDIFICIO CEPRE  →  HUALCARA | HUALCARA › EDIFICIO CEPRE | PISO 01  →  HUALCARA | HUALCARA › EDIFICIO CEPRE › PISO 01 | SALON 01', false],
            ['- La superior debe estar en la misma sede (en esta hoja o ya en GAPTI).', false],
            ['- UNIR A (ID): si una fila es copia de otra ubicación (el mismo ambiente dos veces), pon aquí el ID de la que se conserva:', false],
            ['  sus bienes pasan a esa y la copia se elimina. Solo en filas con ID; el resto de la fila no se carga.', false],
            ['- Tipos: ' . implode(', ', H::TIPOS_UBICACION) . '. Salón = AULA.', false],
            ['', false],
            ['Colaboradores', true],
            ['- DNI: 8 dígitos (o el documento que corresponda); se guarda como texto.', false],
            ['- SEDE y DEPENDENCIA van juntas. Si esa dependencia aún no está en esa sede, se agrega sola a "Dependencias por sede".', false],
            ['- Fechas en formato dd/mm/aaaa.', false],
            ['', false],
            ['Cargar', true],
            ['1. Revisar sin cambiar nada:  php artisan carga-inicial:importar <archivo.xlsx> --dry-run', false],
            ['2. Si el reporte no tiene errores:  php artisan carga-inicial:importar <archivo.xlsx>', false],
            ['Si hay un solo error no se carga nada; el reporte dice hoja, fila y qué corregir.', false],
        ];
        foreach ($lineas as $n => [$texto, $negrita]) {
            $hoja->setCellValue([1, $n + 1], $texto);
            if ($negrita) {
                $hoja->getStyle([1, $n + 1])->getFont()->setBold(true)->setSize($n === 0 ? 14 : 11);
            }
        }
        $hoja->getColumnDimension('A')->setWidth(140);
    }
}
