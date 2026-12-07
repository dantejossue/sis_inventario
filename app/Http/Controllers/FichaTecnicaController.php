<?php

namespace App\Http\Controllers;

use App\Models\Activo;
use App\Models\ActivoTecnico;
use App\Models\AuditoriaCambio;
use App\Models\CategoriaActivo;
use App\Models\Ubicacion;
use App\Support\FichaTecnica\FichaTecnica;
use App\Support\FichaTecnica\PerfilTecnico;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Ficha técnica por secciones (pestaña Técnico de la ficha del activo), su
 * impresión y el reporte Excel por perfil. Los campos de cada sección los
 * define App\Support\FichaTecnica\PerfilTecnico.
 */
class FichaTecnicaController extends Controller
{
    /** Guarda una sección de la ficha y registra lo que cambió. */
    public function update(Request $request, int $id, string $seccion)
    {
        $activo = Activo::with(['categoria', 'activoTecnico'])->findOrFail($id);
        $ficha  = FichaTecnica::de($activo);
        abort_if(! $ficha || ! PerfilTecnico::tieneSeccion($ficha->perfil, $seccion), 404);

        $volver    = route('activos.ver', $activo->id_activo) . '#tab-tecnico';
        $validador = Validator::make(
            $request->all(),
            PerfilTecnico::reglas($ficha->perfil, $seccion),
            [],
            PerfilTecnico::atributosValidacion($ficha->perfil, $seccion),
        );

        if ($validador->fails()) {
            return redirect()->to($volver)
                ->withErrors($validador, 'ficha')
                ->withInput()
                ->with('seccion_tecnica', $seccion)
                ->with('editar_seccion_tecnica', $seccion);
        }

        $tecnico = $activo->activoTecnico ?? new ActivoTecnico([
            'id_activo'        => $activo->id_activo,
            'estado_operativo' => ActivoTecnico::estadoOperativoPara($activo->situacion_actual),
        ]);

        $antes   = [];
        $despues = [];
        foreach (PerfilTecnico::campos($ficha->perfil, $seccion) as $campo => $def) {
            $nuevo  = PerfilTecnico::normalizar($def, $request->input($campo));
            $actual = $tecnico->valor($campo);

            if ($this->distinto($actual, $nuevo)) {
                $antes[$campo]   = $actual;
                $despues[$campo] = $nuevo;
                $tecnico->asignar($campo, $nuevo);
            }
        }

        $titulo = PerfilTecnico::seccion($seccion)['titulo'];

        if (! $despues) {
            return redirect()->to($volver)
                ->with('seccion_tecnica', $seccion)
                ->with('ficha_ok', "Sin cambios en {$titulo}.");
        }

        $tecnico->save();
        AuditoriaCambio::registrar(FichaTecnica::ENTIDAD_AUDITORIA, $activo->id_activo, 'ACTUALIZAR', $antes, $despues, $titulo);

        return redirect()->to($volver)
            ->with('seccion_tecnica', $seccion)
            ->with('ficha_ok', "{$titulo}: cambios guardados.");
    }

    /** Ficha técnica en una hoja lista para imprimir o guardar como PDF. */
    public function imprimir(int $id)
    {
        $activo = Activo::with(['categoria', 'marca', 'modelo', 'responsable', 'ubicacion.sede', 'activoTecnico'])->findOrFail($id);
        $ficha  = FichaTecnica::de($activo);
        abort_if(! $ficha, 404);

        $ubicacionesPorId = Ubicacion::get(['id_ubicacion', 'id_ubicacion_padre', 'nombre'])->keyBy('id_ubicacion');

        return view('content.activos.ficha-tecnica-imprimir', [
            'activo'        => $activo,
            'ficha'         => $ficha,
            'rutaUbicacion' => ActivoController::rutaUbicacion($activo->ubicacion, $ubicacionesPorId),
            'ultimoCambio'  => $ficha->historial()->first(),
        ]);
    }

    /**
     * Excel de fichas técnicas: una hoja por perfil, con los datos del activo y
     * una columna por cada campo de su perfil. ?perfil=RED deja solo esa hoja.
     */
    public function exportarExcel(Request $request)
    {
        $perfiles = $request->filled('perfil')
            ? array_intersect([$request->string('perfil')->toString()], array_keys(PerfilTecnico::PERFILES))
            : array_keys(PerfilTecnico::PERFILES);
        abort_if(! $perfiles, 404);

        $ubicacionesPorId = Ubicacion::get(['id_ubicacion', 'id_ubicacion_padre', 'nombre'])->keyBy('id_ubicacion');
        $spreadsheet      = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);

        foreach ($perfiles as $perfil) {
            $categorias = CategoriaActivo::where('perfil_tecnico', $perfil)->pluck('id_categoria');
            if ($categorias->isEmpty() && count($perfiles) > 1) {
                continue;
            }

            $campos      = PerfilTecnico::camposDelPerfil($perfil);
            $encabezados = array_merge(
                ['Código patrimonial', 'Código interno', 'Categoría', 'Marca', 'Modelo', 'Número de serie', 'Situación', 'Condición', 'Ubicación', 'Responsable', 'Estado operativo'],
                array_column($campos, 'label'),
            );

            $filas = Activo::with(['categoria', 'marca', 'modelo', 'responsable', 'ubicacion', 'activoTecnico'])
                ->whereIn('id_categoria', $categorias)
                ->orderBy('codigo_patrimonial')
                ->get()
                ->map(function (Activo $a) use ($ubicacionesPorId) {
                    $ficha = FichaTecnica::de($a);
                    $t     = $a->activoTecnico;

                    return array_merge([
                        $a->codigo_patrimonial,
                        $a->codigo_interno,
                        $a->categoria?->nombre,
                        $a->marca?->nombre,
                        $a->modelo?->nombre,
                        $a->numero_serie,
                        $a->situacionLabel(),
                        $a->condicionLabel(),
                        ActivoController::rutaUbicacion($a->ubicacion, $ubicacionesPorId),
                        $a->responsable?->nombre_completo,
                        $t ? ucfirst(mb_strtolower(str_replace('_', ' ', (string) $t->estado_operativo))) : null,
                    ], array_values($ficha?->textos() ?? []));
                })
                ->all();

            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle(mb_substr(PerfilTecnico::nombre($perfil), 0, 31));
            $sheet->fromArray($encabezados, null, 'A1');
            if ($filas) {
                // Como texto: códigos y series no deben perder ceros ni volverse notación científica.
                foreach ($filas as $i => $fila) {
                    foreach (array_values($fila) as $j => $valor) {
                        if ($valor !== null && $valor !== '') {
                            $sheet->setCellValueExplicit([$j + 1, $i + 2], (string) $valor, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                        }
                    }
                }
            }

            $ultima = Coordinate::stringFromColumnIndex(count($encabezados));
            $sheet->getStyle("A1:{$ultima}1")->getFont()->setBold(true);
            $sheet->getStyle("A1:{$ultima}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E2F3');
            $sheet->freezePane('C2');
            $sheet->setAutoFilter("A1:{$ultima}1");
            for ($i = 1; $i <= count($encabezados); $i++) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
            }
        }

        if ($spreadsheet->getSheetCount() === 0) {
            $spreadsheet->createSheet()->setTitle('Sin datos')->setCellValue('A1', 'Ninguna categoría tiene perfil técnico.');
        }
        $spreadsheet->setActiveSheetIndex(0);

        $sufijo = count($perfiles) === 1 ? '_' . mb_strtolower($perfiles[array_key_first($perfiles)]) : '';
        $nombre = 'fichas_tecnicas' . $sufijo . '_' . now()->format('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            IOFactory::createWriter($spreadsheet, 'Xlsx')->save('php://output');
        }, $nombre, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** Compara valores de la ficha sin que 1 y "1" o 0 y false cuenten como cambio. */
    private function distinto(mixed $actual, mixed $nuevo): bool
    {
        if ($actual === null || $actual === '' || $nuevo === null) {
            return ($actual === null || $actual === '') !== ($nuevo === null);
        }

        return is_bool($nuevo) ? (bool) $actual !== $nuevo : (string) $actual !== (string) $nuevo;
    }
}
