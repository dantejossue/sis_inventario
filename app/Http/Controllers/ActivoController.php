<?php

namespace App\Http\Controllers;

use App\Models\Activo;
use App\Models\ActivoTecnico;
use App\Models\AuditoriaCambio;
use App\Models\BajaActivo;
use App\Models\CategoriaActivo;
use App\Models\Colaborador;
use App\Models\DetalleMovimientoActivo;
use App\Models\DocumentoAdjunto;
use App\Models\Mantenimiento;
use App\Models\Marca;
use App\Models\Modelo;
use App\Models\Ubicacion;
use App\Support\EstadoSiga;
use App\Support\NumeroSerie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class ActivoController extends Controller
{
    /** Extensiones permitidas para documentos/evidencias del activo. */
    private const EXT_DOCUMENTOS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'rar'];

    public function index()
    {
        $ubicacionesPorId = Ubicacion::get(['id_ubicacion', 'id_ubicacion_padre', 'nombre'])
            ->keyBy('id_ubicacion');

        // H1: bienes a los que SIGA les cambió la categoría, marca o modelo (aviso informativo).
        $avisoCatalogo = DB::table('siga_asset_snapshots')->whereNotNull('aviso_catalogo')
            ->pluck('id_activo')->flip();

        $activos = Activo::with('marca', 'modelo', 'ubicacion.sede', 'responsable', 'categoria', 'activoTecnico')
            ->get()
            ->map(fn($a) => static::formatActivo($a, $ubicacionesPorId)
                + ['aviso_catalogo_siga' => $avisoCatalogo->has($a->id_activo)])
            ->values();

        // Para el modal de movimiento: nombre completo + dependencia (para el
        // select2 con subtexto). Sin cargo (por pedido).
        $colaboradores = Colaborador::with('sedeDependencia.dependencia')
            ->where('estado', 'ACTIVO')
            ->orderBy('per_apepat')->orderBy('per_apemat')->orderBy('per_nombre')
            ->get()
            ->map(fn($c) => [
                'id'          => $c->id_colaborador,
                'nombre'      => trim("{$c->per_apepat} " . ($c->per_apemat ? "{$c->per_apemat} " : '') . ", {$c->per_nombre}"),
                'dependencia' => $c->sedeDependencia?->dependencia?->nombre_dependencia ?? 'Sin dependencia',
            ])
            ->values();

        $ubicaciones = Ubicacion::with('sede:id_sede,nombre_sede')
            ->where('estado', 'ACTIVO')
            ->orderBy('id_sede')
            ->orderBy('tipo')
            ->orderBy('nombre')
            ->get(['id_ubicacion', 'id_sede', 'nombre', 'tipo', 'codigo']);

        $kpis = static::kpisListado($activos);

        return view('content.activos.index', compact('activos', 'kpis', 'colaboradores', 'ubicaciones'));
    }

    /**
     * Cifras de las tarjetas del listado. "Total" cuenta solo los vigentes:
     * los dados de baja son historia y el listado los oculta por defecto
     * (diagnóstico 2026-11-30, §2).
     *
     * @param  \Illuminate\Support\Collection<int, array>  $activos  filas de formatActivo()
     */
    public static function kpisListado($activos): array
    {
        $porSituacion = collect($activos)->countBy('situacion_actual');

        return [
            'total'         => collect($activos)->count() - ($porSituacion['DADO_DE_BAJA'] ?? 0),
            'disponible'    => $porSituacion['DISPONIBLE'] ?? 0,
            'en_uso'        => $porSituacion['EN_USO'] ?? 0,
            'prestamo'      => $porSituacion['EN_PRESTAMO'] ?? 0,
            'mantenimiento' => $porSituacion['EN_MANTENIMIENTO'] ?? 0,
            'observado'     => $porSituacion['OBSERVADO'] ?? 0,
            'baja'          => $porSituacion['DADO_DE_BAJA'] ?? 0,
        ];
    }

    /**
     * Catálogos del formulario en cascada categoría → marca → modelo. Solo los
     * ACTIVOS, más los que ya tiene el activo editado (aunque estén inactivos)
     * para no perderlos al guardar.
     */
    private function catalogos(?Activo $activo = null): array
    {
        $activosOEnUso = fn (string $columna, $valor) => fn ($q) => $q
            ->where('estado', 'ACTIVO')
            ->when($valor !== null, fn ($q) => $q->orWhere($columna, $valor));

        return [
            // Modelos de todas las marcas: el JS muestra solo los de la marca elegida,
            // primero los que sugieren la categoría del activo.
            'modelos' => Modelo::with('categoriaActivo:id_categoria,nombre')
                ->where($activosOEnUso('id_modelo', $activo?->id_modelo))
                ->orderBy('nombre')
                ->get()
                ->map(fn($m) => [
                    'id_modelo'        => $m->id_modelo,
                    'id_marca'         => $m->id_marca,
                    'nombre'           => $m->nombre,
                    'id_categoria'     => $m->id_categoria,
                    'categoria_nombre' => $m->categoriaActivo?->nombre,
                ])
                ->values(),
            'marcas' => Marca::where($activosOEnUso('id_marca', $activo?->id_marca))
                ->orderBy('nombre')
                ->get(['id_marca', 'nombre']),
            'categorias' => CategoriaActivo::where($activosOEnUso('id_categoria', $activo?->id_categoria))
                ->orderBy('nombre')
                ->get(['id_categoria', 'nombre', 'icono', 'requiere_ficha_tecnica']),
            // Condición/situación son ENUM directos (brief OTI): se ofrecen como
            // pares código→etiqueta, no como catálogo en BD.
            'condiciones' => Activo::CONDICION_LABELS,
            'situaciones' => Activo::SITUACION_LABELS,
            'colaboradores' => Colaborador::where('estado', 'ACTIVO')
                ->orderBy('per_apepat')
                ->get(),
            'ubicaciones' => Ubicacion::with('sede')
                ->where('estado', 'ACTIVO')
                ->orderBy('id_sede')
                ->orderBy('tipo')
                ->orderBy('nombre')
                ->get(),
        ];
    }

    public function create()
    {
        [
            'modelos' => $modelos,
            'marcas' => $marcas,
            'condiciones' => $condiciones,
            'situaciones' => $situaciones,
            'colaboradores' => $colaboradores,
            'ubicaciones' => $ubicaciones,
            'categorias' => $categorias,
        ] = $this->catalogos();

        return view('content.activos.create', compact('modelos', 'marcas', 'condiciones', 'situaciones', 'colaboradores', 'ubicaciones', 'categorias') + ['activo' => null]);
    }

    public function edit(int $id)
    {
        $activo = Activo::with('activoTecnico')->findOrFail($id);

        [
            'modelos' => $modelos,
            'marcas' => $marcas,
            'condiciones' => $condiciones,
            'situaciones' => $situaciones,
            'colaboradores' => $colaboradores,
            'ubicaciones' => $ubicaciones,
            'categorias' => $categorias,
        ] = $this->catalogos($activo);

        // Aviso (no bloqueo) si otros activos tienen la misma serie normalizada.
        $avisoSerie = NumeroSerie::avisoRepetida($activo->numero_serie, $activo->id_activo);

        return view('content.activos.edit', compact('activo', 'modelos', 'marcas', 'condiciones', 'situaciones', 'colaboradores', 'ubicaciones', 'categorias', 'avisoSerie'));
    }

    /**
     * Ficha completa del activo: datos generales, técnicos, SIGA,
     * movimientos, documentos y trazabilidad derivada.
     */
    public function show(int $id)
    {
        $activo = Activo::with([
            'marca',
            'modelo',
            'categoria',
            'responsable.sedeDependencia.dependencia',
            'responsable.sedeDependencia.sede',
            'ubicacion.sede',
            'activoTecnico',
            'creadoPor.colaborador',
            'actualizadoPor.colaborador',
            'documentos.subidoPor.colaborador',
            'historialCondicion.registradoPor.colaborador',
        ])->findOrFail($id);

        // Garantiza que el activo tenga token QR para la etiqueta de la ficha.
        $activo->ensureQrToken();

        $ubicacionesPorId = Ubicacion::get(['id_ubicacion', 'id_ubicacion_padre', 'nombre'])
            ->keyBy('id_ubicacion');
        $rutaUbicacion = static::rutaUbicacion($activo->ubicacion, $ubicacionesPorId);

        // Historial de movimientos del activo (más reciente primero).
        $movimientos = DetalleMovimientoActivo::with([
            'movimiento.registradoPor.colaborador',
            'responsableOrigen',
            'responsableDestino',
            'ubicacionOrigen',
            'ubicacionDestino',
        ])
            ->where('id_activo', $id)
            ->get()
            ->sortByDesc(fn($d) => $d->movimiento?->fecha_registro)
            ->values();

        $mantenimientos = Mantenimiento::with('tecnicoResponsable')
            ->where('id_activo', $id)
            ->orderByDesc('id_mantenimiento')
            ->get();

        $bajas = BajaActivo::where('id_activo', $id)
            ->orderByDesc('id_baja')
            ->get();

        $eventos = $this->lineaDeTiempo($activo, $movimientos, $mantenimientos, $bajas);

        // Lo último que dijo SIGA: explica el Estado SIGA (conflicto, no encontrado).
        $snapshotSiga = DB::table('siga_asset_snapshots')->where('id_activo', $activo->id_activo)->first();

        return view('content.activos.ver', compact(
            'activo',
            'rutaUbicacion',
            'movimientos',
            'mantenimientos',
            'bajas',
            'eventos',
            'snapshotSiga'
        ));
    }

    /**
     * Trazabilidad derivada de los hechos registrados del activo
     * (registro/importación, movimientos, documentos, última edición),
     * ordenada del más reciente al más antiguo.
     */
    private function lineaDeTiempo(Activo $activo, $movimientos, $mantenimientos = null, $bajas = null): \Illuminate\Support\Collection
    {
        $nombreUsuario = fn($u) => $u?->colaborador?->nombre_completo ?: ($u?->nombre_usuario ?? 'Sistema');
        $eventos = collect();

        $origenes = [
            'EXCEL'          => 'Activo cargado desde Excel',
            'MANUAL'         => 'Activo registrado manualmente',
            'REGULARIZACION' => 'Activo registrado por regularización',
        ];
        $eventos->push([
            'fecha'   => $activo->creado_en,
            'tipo'    => 'registro',
            'titulo'  => $origenes[$activo->origen_registro] ?? 'Activo registrado',
            'detalle' => 'Registrado por ' . $nombreUsuario($activo->creadoPor),
            'icono'   => 'bx-plus-circle',
            'color'   => 'primary',
        ]);

        foreach ($movimientos as $det) {
            $mov = $det->movimiento;
            if (! $mov) {
                continue;
            }
            $origen  = $det->responsableOrigen?->nombre_completo ?: ($det->ubicacionOrigen?->nombre ?: 'Almacén');
            $destino = $det->responsableDestino?->nombre_completo ?: ($det->ubicacionDestino?->nombre ?: '—');
            // Detalle enriquecido: condición de salida → retorno, si se registró.
            $condMov = $det->condicion_salida
                ? (Activo::CONDICION_LABELS[$det->condicion_salida] ?? $det->condicion_salida)
                . ($det->condicion_retorno ? ' → ' . (Activo::CONDICION_LABELS[$det->condicion_retorno] ?? $det->condicion_retorno) : '')
                : null;
            $eventos->push([
                'fecha'   => $mov->fecha_registro,
                'tipo'    => 'movimiento',
                'titulo'  => 'Movimiento ' . ($mov->codigo_movimiento ?: '#' . $mov->id_movimiento)
                    . ' · ' . ucfirst(strtolower(str_replace('_', ' ', $mov->tipo))),
                'detalle' => "De {$origen} hacia {$destino}. Registrado por " . $nombreUsuario($mov->registradoPor)
                    . ($condMov ? ' · Condición: ' . $condMov : ''),
                'icono'   => 'bx-transfer-alt',
                'color'   => 'warning',
            ]);
        }

        foreach ($mantenimientos ?? [] as $mant) {
            $resultadoMant = $mant->resultado_atencion
                ? ' · Resultado: ' . ucfirst(strtolower(str_replace('_', ' ', $mant->resultado_atencion)))
                : '';
            $eventos->push([
                'fecha'   => $mant->creado_en,
                'tipo'    => 'mantenimiento',
                'titulo'  => "Mantenimiento {$mant->codigo} · " . ucfirst(strtolower(str_replace('_', ' ', $mant->tipo_mantenimiento))),
                'detalle' => \Illuminate\Support\Str::limit($mant->descripcion, 120)
                    . ' · Estado: ' . ucfirst(strtolower(str_replace('_', ' ', $mant->estado))) . $resultadoMant,
                'icono'   => 'bx-wrench',
                'color'   => 'danger',
            ]);
        }

        foreach ($bajas ?? [] as $baja) {
            $eventos->push([
                'fecha'   => $baja->creado_en,
                'tipo'    => 'baja',
                'titulo'  => "Propuesta de baja {$baja->codigo} · " . ucfirst(strtolower(str_replace('_', ' ', $baja->causal_baja))),
                'detalle' => \Illuminate\Support\Str::limit($baja->motivo, 120)
                    . ' · Estado: ' . ucfirst(strtolower(str_replace('_', ' ', $baja->estado))),
                'icono'   => 'bx-down-arrow-circle',
                'color'   => 'secondary',
            ]);
            if ($baja->fecha_baja) {
                $eventos->push([
                    'fecha'   => $baja->fecha_baja,
                    'tipo'    => 'baja',
                    'titulo'  => "Baja ejecutada ({$baja->codigo})",
                    'detalle' => 'El activo quedó DADO DE BAJA formalmente.',
                    'icono'   => 'bx-x-circle',
                    'color'   => 'danger',
                ]);
            }
        }

        foreach ($activo->documentos as $doc) {
            $eventos->push([
                'fecha'   => $doc->creado_en,
                'tipo'    => 'documento',
                'titulo'  => 'Documento adjuntado: ' . $doc->tipo_documento,
                'detalle' => ($doc->nombre_original ?: basename((string) $doc->archivo))
                    . ' · Subido por ' . $nombreUsuario($doc->subidoPor),
                'icono'   => 'bx-file',
                'color'   => 'info',
            ]);
        }

        // Cambios de condición física (edición manual y regularización): los demás
        // ya quedan implícitos en sus eventos (devolución, mantenimiento, baja).
        foreach ($activo->historialCondicion as $hc) {
            if (! in_array($hc->origen, ['EDICION_MANUAL', 'REGULARIZACION', 'OTRO'], true)) {
                continue;
            }
            $de = $hc->condicion_anterior
                ? (Activo::CONDICION_LABELS[$hc->condicion_anterior] ?? $hc->condicion_anterior) . ' → '
                : '';
            $eventos->push([
                'fecha'   => $hc->creado_en,
                'tipo'    => 'condicion',
                'titulo'  => 'Cambio de condición: ' . $de . (Activo::CONDICION_LABELS[$hc->condicion_nueva] ?? $hc->condicion_nueva),
                'detalle' => ($hc->motivo ? $hc->motivo . ' · ' : '') . 'Registrado por ' . $nombreUsuario($hc->registradoPor),
                'icono'   => 'bx-pulse',
                'color'   => 'info',
            ]);
        }

        if ($activo->actualizado_en && $activo->actualizado_en != $activo->creado_en) {
            $eventos->push([
                'fecha'   => $activo->actualizado_en,
                'tipo'    => 'edicion',
                'titulo'  => 'Datos del activo actualizados',
                'detalle' => 'Última modificación por ' . $nombreUsuario($activo->actualizadoPor),
                'icono'   => 'bx-edit',
                'color'   => 'success',
            ]);
        }

        return $eventos
            ->filter(fn($e) => $e['fecha'])
            ->map(function ($e) {
                $e['fecha'] = $e['fecha'] instanceof \Carbon\Carbon ? $e['fecha'] : \Carbon\Carbon::parse($e['fecha']);
                return $e;
            })
            ->sortByDesc('fecha')
            ->values();
    }

    public function store(Request $request)
    {
        $request->validate([
            'id_categoria'        => 'required|integer|exists:categoria_activo,id_categoria',
            'id_marca'            => 'required|integer|exists:marca,id_marca',
            'id_modelo'           => $this->reglaModeloDeLaMarca($request),
            'condicion_actual'    => ['required', 'in:' . implode(',', Activo::CONDICIONES)],
            'codigo_patrimonial'  => ['required', 'string', 'regex:' . Activo::FORMATO_SBN, 'unique:activo,codigo_patrimonial'],
            // Opcional al crear: si se deja vacío, Activo lo genera (TI- + id con 6 dígitos).
            'codigo_interno'      => 'nullable|string|max:50|unique:activo,codigo_interno',
            'numero_serie'        => 'required|string|max:150|unique:activo,numero_serie',
            'descripcion'         => 'nullable|string|max:255',
            'imagen'              => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'fecha_adquisicion'   => 'nullable|date',
            'fecha_asignacion'    => 'nullable|date',
            'valor_compra'        => 'nullable|numeric|min:0',
            'proveedor'           => 'nullable|string|max:150',
            'garantia_inicio'     => 'nullable|date',
            'garantia_fin'        => 'nullable|date|after_or_equal:garantia_inicio',
            'observaciones'       => 'nullable|string',
            'id_responsable_actual' => 'required|integer|exists:colaboradores,id_colaborador',
            'id_ubicacion_actual'   => ['required', 'integer', 'exists:ubicaciones,id_ubicacion', $this->reglaUbicacionHoja()],
        ] + $this->reglasTecnicas() + $this->reglasPatrimoniales(), self::MENSAJES_CATALOGO + [
            'condicion_actual.required'     => 'La condición es obligatoria.',
            'condicion_actual.in'           => 'La condición seleccionada no es válida.',
            'codigo_patrimonial.required'   => 'El código patrimonial es obligatorio (identificador del activo).',
            'codigo_patrimonial.unique'     => 'Ya existe un activo con ese código patrimonial.',
            'codigo_patrimonial.regex'      => 'El código patrimonial es el código SBN: 12 dígitos, sin guiones ni letras.',
            'codigo_interno.required'       => 'El código interno es obligatorio.',
            'codigo_interno.unique'         => 'Ya existe un activo con ese código interno.',
            'numero_serie.required'         => 'El número de serie es obligatorio.',
            'numero_serie.unique'           => 'Ese número de serie ya está registrado.',
            'id_responsable_actual.required' => 'Debes asignar un responsable.',
            'id_ubicacion_actual.required'  => 'Debes seleccionar la ubicación física.',
            'imagen.image'                  => 'El archivo debe ser una imagen.',
            'imagen.max'                    => 'La imagen no puede superar los 2 MB.',
            'garantia_fin.after_or_equal'   => 'La fecha de fin de garantía debe ser igual o posterior al inicio.',
        ]);

        $idCategoria = (int) $request->id_categoria;

        // La situación es derivada del ciclo de vida: si nace con responsable
        // queda EN_USO; si no, DISPONIBLE (listo para prestar/transferir luego).
        $situacionInicial = $request->id_responsable_actual ? 'EN_USO' : 'DISPONIBLE';

        $activo = Activo::create([
            'id_marca'              => (int) $request->id_marca,
            'id_modelo'             => $request->id_modelo ?: null,
            'id_categoria'          => $idCategoria,
            'condicion_actual'      => $request->condicion_actual,
            'situacion_actual'      => $situacionInicial,
            'id_responsable_actual' => $request->id_responsable_actual ?: null,
            'id_ubicacion_actual'   => $request->id_ubicacion_actual ?: null,
            'codigo_interno'        => $request->codigo_interno ? strtoupper(trim($request->codigo_interno)) : null,
            'codigo_patrimonial'    => trim($request->codigo_patrimonial),
            'numero_serie'          => $request->numero_serie ? trim($request->numero_serie) : null,
            'descripcion'           => $request->descripcion ? trim($request->descripcion) : null,
            'imagen'                => $request->hasFile('imagen')
                ? $request->file('imagen')->store('activos', 'public')
                : null,
            'fecha_adquisicion'     => $request->fecha_adquisicion ?: null,
            'fecha_asignacion'      => $request->fecha_asignacion ?: null,
            'valor_compra'          => $request->valor_compra ?: null,
            'proveedor'             => $request->proveedor ? strtoupper(trim($request->proveedor)) : null,
            'garantia_inicio'       => $request->garantia_inicio ?: null,
            'garantia_fin'          => $request->garantia_fin ?: null,
            'observaciones'         => $request->observaciones ? trim($request->observaciones) : null,
            'qr_token'              => (string) Str::uuid(),
            'creado_por'            => Auth::id(),
        ] + $this->datosPatrimoniales($request));

        $this->guardarFichaTecnica($activo, $idCategoria, $request);
        $this->guardarDocumentos($activo, $request);

        AuditoriaCambio::registrar('ACTIVO', $activo->id_activo, 'CREAR', null, [
            'codigo_interno' => $activo->codigo_interno,
            'situacion'      => $activo->situacion_actual,
            'condicion'      => $activo->condicion_actual,
        ]);

        return redirect()->route('activos.index')
            ->with('success', 'Activo registrado correctamente.')
            ->with('warning', NumeroSerie::avisoRepetida($activo->numero_serie, $activo->id_activo));
    }

    public function update(Request $request, int $id)
    {
        $activo = Activo::findOrFail($id);

        // Snapshot de campos sensibles para la auditoría (ubicación/responsable/condición).
        $antes = $activo->only(['id_ubicacion_actual', 'id_responsable_actual', 'condicion_actual']);

        $vinculadoASiga = $activo->vinculadoASiga();

        $request->validate([
            'id_categoria'        => 'required|integer|exists:categoria_activo,id_categoria',
            // Obligatoria, salvo en el activo que ya no la tenía (SIGA sin marca).
            'id_marca'            => ($activo->id_marca === null ? 'nullable' : 'required') . '|integer|exists:marca,id_marca',
            'id_modelo'           => $this->reglaModeloDeLaMarca($request),
            'condicion_actual'    => ['required', 'in:' . implode(',', Activo::CONDICIONES)],
            // En un activo vinculado a SIGA es de solo lectura: lo asigna SIGA y siga:sync lo
            // usa para encontrar el bien si no encuentra su codigo_siga. Lo enviado se ignora.
            'codigo_patrimonial'  => $vinculadoASiga
                ? 'nullable'
                : ['required', 'string', 'regex:' . Activo::FORMATO_SBN, "unique:activo,codigo_patrimonial,{$id},id_activo"],
            'codigo_interno'      => "required|string|max:50|unique:activo,codigo_interno,{$id},id_activo",
            // Activos de SIGA: la serie es la que trae SIGA (vacía, "S/S" o repetida en kits),
            // así que no se exige ni se bloquea; si se repite, solo se avisa al guardar.
            'numero_serie'        => $activo->codigo_siga !== null
                ? 'nullable|string|max:150'
                : "required|string|max:150|unique:activo,numero_serie,{$id},id_activo",
            'descripcion'         => 'nullable|string|max:255',
            'imagen'              => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'fecha_adquisicion'   => 'nullable|date',
            'fecha_asignacion'    => 'nullable|date',
            'valor_compra'        => 'nullable|numeric|min:0',
            'proveedor'           => 'nullable|string|max:150',
            'garantia_inicio'     => 'nullable|date',
            'garantia_fin'        => 'nullable|date|after_or_equal:garantia_inicio',
            'observaciones'       => 'nullable|string',
            // Un bien que llegó de SIGA "Por ubicar" (o sin responsable resuelto) se
            // puede editar sin inventarle uno; si ya lo tiene, no se puede quitar.
            'id_responsable_actual' => [$activo->id_responsable_actual ? 'required' : 'nullable', 'integer', 'exists:colaboradores,id_colaborador'],
            'id_ubicacion_actual'   => [$activo->id_ubicacion_actual ? 'required' : 'nullable', 'integer', 'exists:ubicaciones,id_ubicacion', $this->reglaUbicacionHoja()],
        ] + $this->reglasTecnicas() + $this->reglasPatrimoniales($activo), self::MENSAJES_CATALOGO + [
            'condicion_actual.required'     => 'La condición es obligatoria.',
            'condicion_actual.in'           => 'La condición seleccionada no es válida.',
            'codigo_patrimonial.required'   => 'El código patrimonial es obligatorio (identificador del activo).',
            'codigo_patrimonial.unique'     => 'Ya existe un activo con ese código patrimonial.',
            'codigo_patrimonial.regex'      => 'El código patrimonial es el código SBN: 12 dígitos, sin guiones ni letras.',
            'codigo_interno.required'       => 'El código interno es obligatorio.',
            'codigo_interno.unique'         => 'Ya existe un activo con ese código interno.',
            'numero_serie.required'         => 'El número de serie es obligatorio.',
            'numero_serie.unique'           => 'Ese número de serie ya está registrado.',
            'id_responsable_actual.required' => 'Debes asignar un responsable.',
            'id_ubicacion_actual.required'  => 'Debes seleccionar la ubicación física.',
            'imagen.image'                  => 'El archivo debe ser una imagen.',
            'imagen.max'                    => 'La imagen no puede superar los 2 MB.',
            'garantia_fin.after_or_equal'   => 'La fecha de fin de garantía debe ser igual o posterior al inicio.',
        ]);

        // La categoría es la del activo: la elige el formulario, nunca el modelo.
        $idCategoria = (int) $request->id_categoria;

        // Motivo obligatorio solo si cambia la condición física (alimenta el historial).
        $condicionCambia = $request->condicion_actual !== $activo->condicion_actual;
        if ($condicionCambia) {
            $request->validate(
                ['motivo_condicion' => 'required|string|max:500'],
                ['motivo_condicion.required' => 'Indica el motivo del cambio de condición.'],
            );
        }

        $imagen = $activo->imagen;
        if ($request->hasFile('imagen')) {
            if ($imagen) {
                Storage::disk('public')->delete($imagen);
            }
            $imagen = $request->file('imagen')->store('activos', 'public');
        }

        // Traza de condición: edición manual (con motivo) si cambió la condición.
        if ($condicionCambia) {
            $activo->marcarOrigenCondicion('EDICION_MANUAL', null, null, trim((string) $request->motivo_condicion));
        }

        $activo->update([
            'id_marca'              => $request->id_marca ?: null,
            'id_modelo'             => $request->id_modelo ?: null,
            'id_categoria'          => $idCategoria,
            'condicion_actual'      => $request->condicion_actual,
            // La situación NO se edita aquí: la gestionan los movimientos.
            'id_responsable_actual' => $request->id_responsable_actual ?: null,
            'id_ubicacion_actual'   => $request->id_ubicacion_actual ?: null,
            'codigo_interno'        => $request->codigo_interno ? strtoupper(trim($request->codigo_interno)) : null,
            'codigo_patrimonial'    => $vinculadoASiga
                ? $activo->codigo_patrimonial
                : trim($request->codigo_patrimonial),
            'numero_serie'          => $request->numero_serie ? trim($request->numero_serie) : null,
            'descripcion'           => $request->descripcion ? trim($request->descripcion) : null,
            'imagen'                => $imagen,
            'fecha_adquisicion'     => $request->fecha_adquisicion ?: null,
            'fecha_asignacion'      => $request->fecha_asignacion ?: null,
            'valor_compra'          => $request->valor_compra ?: null,
            'proveedor'             => $request->proveedor ? strtoupper(trim($request->proveedor)) : null,
            'garantia_inicio'       => $request->garantia_inicio ?: null,
            'garantia_fin'          => $request->garantia_fin ?: null,
            'observaciones'         => $request->observaciones ? trim($request->observaciones) : null,
            'actualizado_por'       => Auth::id(),
        ] + $this->datosPatrimoniales($request, $vinculadoASiga ? $activo : null));

        $this->guardarFichaTecnica($activo, $idCategoria, $request);
        $this->guardarDocumentos($activo, $request);

        $despues = $activo->only(['id_ubicacion_actual', 'id_responsable_actual', 'condicion_actual']);
        if ($antes != $despues) {
            AuditoriaCambio::registrar('ACTIVO', $activo->id_activo, 'ACTUALIZAR', $antes, $despues);
        }

        return redirect()->route('activos.index')
            ->with('success', 'Activo actualizado correctamente.')
            ->with('warning', NumeroSerie::avisoRepetida($activo->numero_serie, $activo->id_activo));
    }

    public function destroy(int $id)
    {
        $activo = Activo::findOrFail($id);

        // Borrado LÓGICO (SoftDeletes): no se elimina el archivo de imagen para
        // poder restaurar el activo íntegro más adelante.
        $activo->delete();

        AuditoriaCambio::registrar('ACTIVO', $activo->id_activo, 'ELIMINAR', [
            'codigo_interno' => $activo->codigo_interno,
        ], null);

        return response()->json([
            'success' => true,
            'message' => 'Activo eliminado correctamente.',
        ]);
    }

    /**
     * Regla de validación: la ubicación elegida debe ser un nodo HOJA, es decir,
     * el último nivel del árbol (un ambiente final sin sub-ubicaciones activas).
     * Refuerza en el servidor lo que el treeview ya restringe en el cliente.
     */
    private function reglaUbicacionHoja(): \Closure
    {
        return function (string $attribute, $value, \Closure $fail) {
            if ($value && Ubicacion::where('id_ubicacion_padre', $value)->where('estado', 'ACTIVO')->exists()) {
                $fail('Debes seleccionar el último nivel de la ubicación (un ambiente final, sin sub-ubicaciones).');
            }
        };
    }

    // ──────────────────────────────────────────────────────────────────
    //  Ficha técnica TI (activo_tecnico)
    // ──────────────────────────────────────────────────────────────────

    /** Columnas de la ficha técnica, capturadas en el form con prefijo tec_. */
    private const CAMPOS_TECNICOS = [
        'procesador',
        'memoria_ram',
        'almacenamiento',
        'tipo_almacenamiento',
        'sistema_operativo',
        'direccion_mac',
        'direccion_ip',
        'nombre_equipo',
        'dominio',
        'licencia_office',
        'antivirus',
        'accesorios',
        'observaciones_tecnicas',
        // estado_operativo NO se captura al registrar: lo gestiona el módulo de
        // mantenimientos. Se conserva su valor (default OPERATIVO al crear la ficha).
    ];

    /** Reglas de validación de la ficha técnica (todas opcionales). */
    private function reglasTecnicas(): array
    {
        return [
            'tec_procesador'             => 'nullable|string|max:150',
            'tec_memoria_ram'            => 'nullable|string|max:60',
            'tec_almacenamiento'         => 'nullable|string|max:100',
            'tec_tipo_almacenamiento'    => 'nullable|in:HDD,SSD,NVME,EMMC,MIXTO,OTRO',
            'tec_sistema_operativo'      => 'nullable|string|max:100',
            'tec_direccion_mac'          => 'nullable|string|max:60',
            'tec_direccion_ip'           => 'nullable|string|max:60',
            'tec_nombre_equipo'          => 'nullable|string|max:100',
            'tec_dominio'                => 'nullable|string|max:100',
            'tec_licencia_office'        => 'nullable|string|max:100',
            'tec_antivirus'              => 'nullable|string|max:100',
            'tec_accesorios'             => 'nullable|string|max:255',
            'tec_observaciones_tecnicas' => 'nullable|string|max:1000',
        ];
    }

    /** Mensajes de categoría, marca y modelo (formulario en cascada). */
    private const MENSAJES_CATALOGO = [
        'id_categoria.required' => 'Selecciona la categoría del activo.',
        'id_marca.required'     => 'Selecciona la marca del activo.',
        'id_modelo.exists'      => 'El modelo elegido no es de la marca seleccionada.',
        'codigo_siga.unique'    => 'Ese código SIGA ya lo tiene otro activo.',
    ];

    /**
     * El modelo es opcional y, si se elige, debe ser de la marca elegida (la
     * base de datos también lo exige: FK compuesta activo_modelo_de_su_marca_foreign).
     */
    private function reglaModeloDeLaMarca(Request $request): array
    {
        return [
            'nullable', 'integer',
            Rule::exists('modelo', 'id_modelo')->where('id_marca', (int) $request->input('id_marca')),
        ];
    }

    /**
     * Crea/actualiza la ficha técnica si la categoría del activo la requiere.
     * Nunca borra una ficha existente (puede traer datos de OCS o cargados a
     * mano): si la categoría no la requiere, simplemente no se toca.
     */
    private function guardarFichaTecnica(Activo $activo, int $idCategoria, Request $request): void
    {
        $requiere = (bool) CategoriaActivo::where('id_categoria', $idCategoria)
            ->value('requiere_ficha_tecnica');

        if (! $requiere) {
            return;
        }

        $datos = [];
        foreach (self::CAMPOS_TECNICOS as $campo) {
            $valor = $request->input("tec_{$campo}");
            $datos[$campo] = is_string($valor) && trim($valor) !== '' ? trim($valor) : null;
        }

        // No se toca estado_operativo aquí: al crear usa el default OPERATIVO y al
        // actualizar se conserva el valor que fijó el módulo de mantenimientos.
        ActivoTecnico::updateOrCreate(['id_activo' => $activo->id_activo], $datos);
    }

    // ──────────────────────────────────────────────────────────────────
    //  Datos patrimoniales referenciales (brief §11) + documentos
    // ──────────────────────────────────────────────────────────────────

    /** Reglas de los datos patrimoniales referenciales y documentos adjuntos. */
    private function reglasPatrimoniales(?Activo $activo = null): array
    {
        return [
            // Un registro de SIGA es un solo activo (UNIQUE activo_codigo_siga_unique).
            'codigo_siga'         => [
                'nullable', 'string', 'max:60',
                Rule::unique('activo', 'codigo_siga')->ignore($activo?->id_activo, 'id_activo'),
            ],
            'numero_pecosa'       => 'nullable|string|max:60',
            'numero_orden_compra' => 'nullable|string|max:80',
            'fecha_alta_siga'     => 'nullable|date',
            'documentos'          => 'nullable|array',
            // Se valida por la EXTENSIÓN del archivo (fiable para .rar, cuyo MIME
            // no siempre detecta bien la regla mimes).
            'documentos.*'        => ['file', 'max:5120', function ($attr, $value, $fail) {
                $ext = strtolower($value->getClientOriginalExtension());
                if (! in_array($ext, self::EXT_DOCUMENTOS, true)) {
                    $fail('Formato no permitido (.' . $ext . '). Usa: ' . implode(', ', self::EXT_DOCUMENTOS) . '.');
                }
            }],
            'tipo_documento'      => 'nullable|string|max:100',
        ];
    }

    /**
     * Normaliza los campos patrimoniales referenciales. En un activo vinculado a
     * SIGA ($vinculado) el código SIGA es de solo lectura: se conserva el suyo,
     * porque es la llave con la que siga:sync reconoce el bien.
     */
    private function datosPatrimoniales(Request $request, ?Activo $vinculado = null): array
    {
        return [
            'codigo_siga'         => $vinculado !== null
                ? $vinculado->codigo_siga
                : ($request->codigo_siga ? strtoupper(trim($request->codigo_siga)) : null),
            'numero_pecosa'       => $request->numero_pecosa ? strtoupper(trim($request->numero_pecosa)) : null,
            'numero_orden_compra' => $request->numero_orden_compra ? strtoupper(trim($request->numero_orden_compra)) : null,
            'fecha_alta_siga'     => $request->fecha_alta_siga ?: null,
        ];
    }

    /**
     * Guarda los documentos/evidencias adjuntados en el propio formulario del
     * activo (disco privado 'local', descarga autenticada), como el módulo de
     * documentos transversal.
     */
    private function guardarDocumentos(Activo $activo, Request $request): void
    {
        if (! $request->hasFile('documentos')) {
            return;
        }

        $tipo = $request->tipo_documento ? trim($request->tipo_documento) : 'OTRO';

        foreach ($request->file('documentos') as $file) {
            if (! $file || ! $file->isValid()) {
                continue;
            }
            $ruta = $file->store('documentos/activo', 'local');

            DocumentoAdjunto::create([
                'entidad_tipo'    => 'ACTIVO',
                'entidad_id'      => $activo->id_activo,
                'tipo_documento'  => $tipo,
                'archivo'         => $ruta,
                'nombre_original' => $file->getClientOriginalName(),
                'extension'       => strtolower($file->getClientOriginalExtension()),
                'tamano_kb'       => (int) round($file->getSize() / 1024),
                'subido_por'      => Auth::id(),
            ]);
        }
    }

    /**
     * Resuelve un QR escaneado: ubica el activo por su token y abre su ficha.
     * La ruta vive dentro del grupo autenticado, así que solo usuarios
     * autorizados (almacén / encargados) pueden ver el detalle.
     */
    public function qrShow(string $token)
    {
        $activo = Activo::where('qr_token', $token)->firstOrFail();

        return redirect()->route('activos.index', ['ver' => $activo->id_activo]);
    }

    /**
     * Vista imprimible de etiquetas (QR + código de barras) para uno o varios
     * activos. Recibe ?ids=1,2,3; sin parámetro genera etiquetas de todos.
     */
    public function etiquetas(Request $request)
    {
        $query = Activo::with('marca', 'modelo')->orderBy('codigo_interno');

        if ($request->filled('ids')) {
            $ids = collect(explode(',', $request->ids))
                ->map(fn($id) => (int) trim($id))
                ->filter()
                ->all();
            $query->whereIn('id_activo', $ids);
        }

        $etiquetas = $query->get()->map(function (Activo $a) {
            return [
                'codigo_interno'     => $a->codigo_interno,
                'codigo_patrimonial' => $a->codigo_patrimonial,
                'modelo'             => $a->marcaModelo(),
                'qr_url'             => route('activos.qr', $a->ensureQrToken()),
            ];
        })->values();

        return view('content.activos.etiquetas', compact('etiquetas'));
    }

    /**
     * Exporta el inventario completo de activos a Excel (.xlsx) con TODAS las
     * columnas de detalle: identificación, modelo/categoría, responsable,
     * ubicación (con ruta jerárquica), adquisición, datos patrimoniales SIGA,
     * ficha técnica y trazabilidad. A diferencia del export de la tabla (que
     * solo vuelca las columnas visibles), este genera el archivo íntegro en el
     * servidor con PhpSpreadsheet, incluyendo todos los activos.
     */
    public function exportarExcel()
    {
        $ubicacionesPorId = Ubicacion::get(['id_ubicacion', 'id_ubicacion_padre', 'nombre'])
            ->keyBy('id_ubicacion');

        $activos = Activo::with([
            'categoria',
            'marca',
            'modelo',
            'responsable.sedeDependencia.dependencia',
            'ubicacion.sede',
            'activoTecnico',
            'creadoPor.colaborador',
            'actualizadoPor.colaborador',
        ])
            ->orderBy('codigo_patrimonial')
            ->get();

        $estadoSigaLabels = Activo::ESTADO_SIGA_LABELS;
        $origenLabels = [
            'EXCEL'          => 'Excel',
            'MANUAL'         => 'Manual',
            'REGULARIZACION' => 'Regularización',
        ];

        $encabezados = [
            'ID',
            'Código patrimonial',
            'Código interno',
            'Número de serie',
            'Categoría',
            'Marca',
            'Modelo',
            'Condición',
            'Situación',
            'Responsable',
            'Cargo del responsable',
            'Dependencia',
            'Sede',
            'Dirección de sede',
            'Ubicación',
            'Tipo de ubicación',
            'Código de ubicación',
            'Ruta de ubicación',
            'Descripción',
            'Fecha de adquisición',
            'Fecha de asignación',
            'Valor de compra',
            'Proveedor',
            'Garantía inicio',
            'Garantía fin',
            'Observaciones',
            'Código SIGA',
            'Número PECOSA',
            'Número orden de compra',
            'Fecha alta SIGA',
            'Estado SIGA',
            'Procesador',
            'Memoria RAM',
            'Almacenamiento',
            'Tipo de almacenamiento',
            'Sistema operativo',
            'Dirección MAC',
            'Dirección IP',
            'Nombre de equipo',
            'Dominio',
            'Licencia Office',
            'Antivirus',
            'Accesorios',
            'Observaciones técnicas',
            'Estado operativo',
            'Origen de registro',
            'Creado por',
            'Creado en',
            'Actualizado por',
            'Actualizado en',
        ];

        $nombreUsuario = fn($u) => $u?->colaborador?->nombre_completo ?: ($u?->nombre_usuario ?? null);
        $fecha         = fn($d) => $d ? \Carbon\Carbon::parse($d)->format('Y-m-d') : null;
        $fechaHora     = fn($d) => $d ? \Carbon\Carbon::parse($d)->format('Y-m-d H:i') : null;

        $filas = $activos->map(function (Activo $a) use ($ubicacionesPorId, $estadoSigaLabels, $origenLabels, $nombreUsuario, $fecha, $fechaHora) {
            $t    = $a->activoTecnico;
            $resp = $a->responsable;
            $ubic = $a->ubicacion;

            return [
                $a->id_activo,
                $a->codigo_patrimonial,
                $a->codigo_interno,
                $a->numero_serie,
                // Categoría y marca del activo; el modelo es opcional.
                $a->categoria?->nombre,
                $a->marca?->nombre,
                $a->modelo?->nombre,
                $a->condicionLabel(),
                $a->situacionLabel(),
                $resp?->nombre_completo,
                $resp ? (Colaborador::CARGOS[$resp->cargo] ?? $resp->cargo) : null,
                $resp?->sedeDependencia?->dependencia?->nombre_dependencia,
                $ubic?->sede?->nombre_sede,
                $ubic?->sede?->ubicacion,
                $ubic?->nombre,
                $ubic?->tipo,
                $ubic?->codigo,
                static::rutaUbicacion($ubic, $ubicacionesPorId),
                $a->descripcion,
                $fecha($a->fecha_adquisicion),
                $fecha($a->fecha_asignacion),
                $a->valor_compra !== null ? (float) $a->valor_compra : null,
                $a->proveedor,
                $fecha($a->garantia_inicio),
                $fecha($a->garantia_fin),
                $a->observaciones,
                $a->codigo_siga,
                $a->numero_pecosa,
                $a->numero_orden_compra,
                $fecha($a->fecha_alta_siga),
                $estadoSigaLabels[$a->estado_siga] ?? $a->estado_siga,
                $t?->procesador,
                $t?->memoria_ram,
                $t?->almacenamiento,
                $t?->tipo_almacenamiento,
                $t?->sistema_operativo,
                $t?->direccion_mac,
                $t?->direccion_ip,
                $t?->nombre_equipo,
                $t?->dominio,
                $t?->licencia_office,
                $t?->antivirus,
                $t?->accesorios,
                $t?->observaciones_tecnicas,
                $t ? ucfirst(strtolower(str_replace('_', ' ', (string) $t->estado_operativo))) : null,
                $origenLabels[$a->origen_registro] ?? $a->origen_registro,
                $nombreUsuario($a->creadoPor),
                $fechaHora($a->creado_en),
                $nombreUsuario($a->actualizadoPor),
                $fechaHora($a->actualizado_en),
            ];
        })->all();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Activos');

        $sheet->fromArray($encabezados, null, 'A1');
        if ($filas) {
            $sheet->fromArray($filas, null, 'A2');
        }

        $ultimaCol = Coordinate::stringFromColumnIndex(count($encabezados));
        $sheet->getStyle("A1:{$ultimaCol}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$ultimaCol}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E2F3');
        $sheet->getStyle("A1:{$ultimaCol}1")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$ultimaCol}1");

        for ($i = 1; $i <= count($encabezados); $i++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }

        $nombre = 'activos_inventario_' . now()->format('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            IOFactory::createWriter($spreadsheet, 'Xlsx')->save('php://output');
        }, $nombre, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Ruta jerárquica completa de la ubicación física (Edificio › Piso › Oficina…),
     * reconstruida subiendo por la cadena de padres a partir del mapa precargado.
     */
    public static function rutaUbicacion(?Ubicacion $ubic, $ubicacionesPorId = null): ?string
    {
        if (! $ubic) {
            return null;
        }

        $cursor = $ubicacionesPorId?->get($ubic->id_ubicacion);
        if (! $cursor) {
            return $ubic->nombre;
        }

        $cadena = [];
        $guard  = 0;
        while ($cursor && $guard++ < 20) {
            array_unshift($cadena, $cursor->nombre);
            $cursor = $cursor->id_ubicacion_padre ? $ubicacionesPorId->get($cursor->id_ubicacion_padre) : null;
        }

        return implode(' › ', $cadena);
    }

    public static function formatActivo(Activo $a, $ubicacionesPorId = null): array
    {
        $responsable = $a->responsable;
        $nombreResponsable = $responsable
            ? trim("{$responsable->per_apepat} " . ($responsable->per_apemat ? "{$responsable->per_apemat}, " : ', ') . "{$responsable->per_nombre}")
            : null;

        $ubic = $a->ubicacion;
        $rutaUbicacion = static::rutaUbicacion($ubic, $ubicacionesPorId);

        return [
            'id_activo'             => $a->id_activo,
            'id_modelo'             => $a->id_modelo,
            'condicion_actual'      => $a->condicion_actual,
            'situacion_actual'      => $a->situacion_actual,
            'id_responsable_actual' => $a->id_responsable_actual,
            'codigo_interno'        => $a->codigo_interno,
            'codigo_patrimonial'    => $a->codigo_patrimonial,
            'codigo_siga'           => $a->codigo_siga,
            'numero_pecosa'         => $a->numero_pecosa,
            'numero_orden_compra'   => $a->numero_orden_compra,
            'fecha_alta_siga'       => $a->fecha_alta_siga?->format('Y-m-d'),
            'estado_siga'           => $a->estado_siga,
            'estado_siga_nombre'    => EstadoSiga::etiqueta($a->estado_siga),
            'estado_siga_motivo'    => EstadoSiga::motivo($a),
            'numero_serie'          => $a->numero_serie,
            'descripcion'           => $a->descripcion,
            'imagen'                => $a->imagen,
            'imagen_url'            => $a->imagen ? asset('storage/' . $a->imagen) : null,
            'qr_token'              => $a->qr_token,
            'qr_url'                => $a->qr_token ? route('activos.qr', $a->qr_token) : null,
            'fecha_adquisicion'     => optional($a->fecha_adquisicion)->format('Y-m-d'),
            'valor_compra'          => $a->valor_compra,
            'proveedor'             => $a->proveedor,
            'garantia_inicio'       => optional($a->garantia_inicio)->format('Y-m-d'),
            'garantia_fin'          => optional($a->garantia_fin)->format('Y-m-d'),
            'observaciones'         => $a->observaciones,
            'modelo_nombre'         => $a->modelo?->nombre ?? '—',
            'marca_nombre'          => $a->marca?->nombre ?? '—',
            'categoria_nombre'      => $a->categoriaEfectiva()?->nombre ?? '—',
            'categoria_icono'       => $a->categoriaEfectiva()?->icono ?: 'bx-package',
            'condicion_nombre'      => $a->condicionLabel(),
            'situacion_nombre'      => $a->situacionLabel(),
            'sede_nombre'           => $ubic?->sede?->nombre_sede ?? '—',
            'sede_direccion'        => $ubic?->sede?->ubicacion,
            'id_ubicacion'          => $a->id_ubicacion_actual,
            'ubicacion_nombre'      => $ubic?->nombre ?? '—',
            'ubicacion_tipo'        => $ubic?->tipo,
            'ubicacion_codigo'      => $ubic?->codigo,
            'ubicacion_descripcion' => $ubic?->descripcion,
            'ubicacion_ruta'        => $rutaUbicacion,
            'responsable_nombre'    => $nombreResponsable,
            'requiere_ficha'        => $a->requiereFichaTecnica(),
            'tecnico_completo'      => (bool) $a->activoTecnico?->tieneEspecificaciones(),
            'tecnico'               => ($t = $a->activoTecnico) ? [
                'procesador'             => $t->procesador,
                'memoria_ram'            => $t->memoria_ram,
                'almacenamiento'         => $t->almacenamiento,
                'tipo_almacenamiento'    => $t->tipo_almacenamiento,
                'sistema_operativo'      => $t->sistema_operativo,
                'direccion_mac'          => $t->direccion_mac,
                'direccion_ip'           => $t->direccion_ip,
                'nombre_equipo'          => $t->nombre_equipo,
                'dominio'                => $t->dominio,
                'licencia_office'        => $t->licencia_office,
                'antivirus'              => $t->antivirus,
                'accesorios'             => $t->accesorios,
                'observaciones_tecnicas' => $t->observaciones_tecnicas,
                'estado_operativo'       => $t->estado_operativo,
            ] : null,
            'ocs_url' => route(
                'activos.ocs.show',
                $a->id_activo
            ),
            'tiene_codigo_patrimonial' =>
            ! empty($a->codigo_patrimonial),
        ];
    }
}
