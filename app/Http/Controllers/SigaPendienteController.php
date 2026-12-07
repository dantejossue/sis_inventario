<?php

namespace App\Http\Controllers;

use App\Models\Activo;
use App\Models\AuditoriaCambio;
use App\Models\CategoriaActivo;
use App\Models\Colaborador;
use App\Models\Dependencia;
use App\Models\Marca;
use App\Models\Modelo;
use App\Models\SigaFamiliaCategoria;
use App\Models\SigaMarca;
use App\Models\SigaModelo;
use App\Models\SigaPendiente;
use App\Models\Ubicacion;
use App\Services\Siga\SigaCorrespondenceResolver;
use App\Services\Siga\SigaEspejo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Pendientes de conciliación SIGA (solo ADMINISTRADOR): valores de SIGA que
 * siga:sync no pudo resolver. Cada uno se asocia a una fila existente del
 * catálogo destino, se crea una fila nueva o se ignora. Lo resuelto queda como
 * alias y se aplica a los activos en la siguiente corrida de siga:sync.
 *
 * Ubicaciones: el contexto es el código SIGA del ambiente ("TIPO-COD"); los
 * pendientes anteriores al 2026-11-30 tienen el id_sede. En ambos casos se
 * puede asociar a una ubicación de cualquier sede, porque en SIGA el ambiente
 * no pertenece a ninguna sede (diagnóstico 2026-11-30, §3).
 */
class SigaPendienteController extends Controller
{
    /** Tabla destino por tipo: [tabla, pk, columna de texto, columna que acota por `contexto`]. */
    private const DESTINOS = [
        'CATEGORIA'   => ['categoria_activo', 'id_categoria', 'nombre', null],
        'MARCA'       => ['marca', 'id_marca', 'nombre', null],
        'MODELO'      => ['modelo', 'id_modelo', 'nombre', 'id_marca'],
        // Sin columna de contexto: se lista cualquier sede (ver queryDestino).
        'UBICACION'   => ['ubicaciones', 'id_ubicacion', 'nombre', null],
        'COLABORADOR' => ['colaboradores', 'id_colaborador', null, null],
        'DEPENDENCIA' => ['dependencias', 'id_dependencia', 'nombre_dependencia', null],
    ];

    public function index(Request $request)
    {
        $tipo   = in_array($request->tipo, SigaPendiente::TIPOS, true) ? $request->tipo : null;
        $estado = $request->input('estado', 'PENDIENTE');
        $estado = in_array($estado, SigaPendiente::ESTADOS, true) ? $estado : null; // null = todos
        $buscar = trim((string) $request->q);

        $pendientes = SigaPendiente::with('resueltoPor.colaborador')
            ->when($tipo, fn ($q) => $q->where('tipo', $tipo))
            ->when($estado, fn ($q) => $q->where('estado', $estado))
            ->when($buscar !== '', fn ($q) => $q->where('valor_origen', 'like', "%{$buscar}%"))
            ->orderByDesc('veces_visto')
            ->orderBy('id_pendiente')
            ->paginate(50)
            ->withQueryString();

        $conteos = SigaPendiente::query()
            ->when($tipo, fn ($q) => $q->where('tipo', $tipo))
            ->selectRaw('estado, COUNT(*) AS n')
            ->groupBy('estado')
            ->pluck('n', 'estado');

        $pendientesPorTipo = SigaPendiente::where('estado', 'PENDIENTE')
            ->selectRaw('tipo, COUNT(*) AS n')
            ->groupBy('tipo')
            ->pluck('n', 'tipo');

        $filas = $pendientes->getCollection();

        // Etiquetas legibles para el contexto (marca del modelo, sede de la ubicación).
        $marcasContexto = Marca::whereIn('id_marca', $filas->where('tipo', 'MODELO')->pluck('contexto')->filter())
            ->pluck('nombre', 'id_marca');
        // Solo los pendientes de ubicación del formato anterior (contexto = id_sede).
        $sedesContexto = DB::table('sedes')
            ->whereIn('id_sede', $filas->where('tipo', 'UBICACION')->pluck('contexto')
                ->reject(fn ($c) => $c === null || SigaCorrespondenceResolver::esCodigoUbicacion($c)))
            ->pluck('nombre_sede', 'id_sede');
        $sedes = DB::table('sedes')->where('estado', 'ACTIVO')->orderBy('nombre_sede')->get(['id_sede', 'nombre_sede']);

        // Nombre de la fila destino de los ya resueltos, agrupado por tipo.
        $destinos = [];
        foreach ($filas->where('estado', 'RESUELTO')->groupBy('tipo') as $t => $grupo) {
            $destinos[$t] = $this->etiquetasDestino($t, $grupo->pluck('id_destino_resuelto')->filter()->all());
        }

        // Enlace al último activo donde se vio (si ya existe en GAPTI).
        $activosPorCodigo = Activo::whereIn('codigo_siga', $filas->pluck('codigo_siga_activo')->filter())
            ->pluck('id_activo', 'codigo_siga');

        $ultimaSync = DB::table('siga_sync_logs')->orderByDesc('id_sync_log')->first();
        // Fecha de la copia de SIGA sobre la que trabaja siga:sync (la deja siga:extraer).
        $espejoExtraidoEn = DB::table('siga_patrimonio_ti')->max('extraido_en');
        // La copia se renueva cada noche; si tiene más de un día, la tarea programada no está corriendo.
        $espejoDesactualizado = $espejoExtraidoEn && now()->diffInHours($espejoExtraidoEn, true) > 26;
        // Última copia de SIGA rechazada por la validación (se borra con la siguiente aceptada).
        $rechazoEspejo = Cache::get(SigaEspejo::CACHE_ULTIMO_RECHAZO);

        $categorias        = CategoriaActivo::where('estado', 'ACTIVO')->orderBy('nombre')->get(['id_categoria', 'nombre']);
        $iconosCategoria   = CategoriaActivo::ICONOS;
        $tiposUbicacion    = Ubicacion::TIPOS;
        $tiposColaborador  = Colaborador::TIPOS;

        return view('content.siga.pendientes.index', compact(
            'pendientes', 'conteos', 'pendientesPorTipo', 'tipo', 'estado', 'buscar',
            'marcasContexto', 'sedesContexto', 'sedes', 'destinos', 'activosPorCodigo', 'ultimaSync', 'espejoExtraidoEn', 'espejoDesactualizado', 'rechazoEspejo',
            'categorias', 'iconosCategoria', 'tiposUbicacion', 'tiposColaborador'
        ));
    }

    /** Opciones para el Select2 de "asociar a existente", acotadas por tipo y contexto. */
    public function opciones(Request $request, int $id): JsonResponse
    {
        $pendiente = SigaPendiente::findOrFail($id);
        $buscar    = trim((string) $request->q);

        $resultados = $this->queryDestino($pendiente)
            ->when($buscar !== '', function ($q) use ($pendiente, $buscar) {
                if ($pendiente->tipo === 'COLABORADOR') {
                    $q->where(fn ($w) => $w
                        ->where('nro_documento', 'like', "%{$buscar}%")
                        ->orWhereRaw("CONCAT_WS(' ', per_nombre, per_apepat, per_apemat) LIKE ?", ["%{$buscar}%"]));
                } elseif ($pendiente->tipo === 'UBICACION') {
                    $q->where(fn ($w) => $w
                        ->where('ubicaciones.nombre', 'like', "%{$buscar}%")
                        ->orWhere('sedes.nombre_sede', 'like', "%{$buscar}%")
                        ->orWhere('ubicaciones.codigo_siga', 'like', "%{$buscar}%"));
                } else {
                    $q->where(self::DESTINOS[$pendiente->tipo][2], 'like', "%{$buscar}%");
                }
            })
            ->limit(30)
            ->get()
            ->map(fn ($r) => ['id' => $r->id, 'text' => $r->texto]);

        return response()->json(['results' => $resultados]);
    }

    /** Asocia el valor de SIGA a una fila YA existente del catálogo destino. */
    public function asociar(Request $request, int $id): JsonResponse
    {
        $pendiente = $this->pendienteAbierto($id);

        $request->validate(
            ['id_destino' => 'required|integer'],
            [
                'id_destino.required' => 'Selecciona la fila de GAPTI a la que corresponde.',
                'id_destino.integer'  => 'Selecciona una fila válida.',
            ]
        );

        $idDestino = (int) $request->id_destino;

        $pk = $pendiente->tipo === 'UBICACION' ? 'ubicaciones.id_ubicacion' : self::DESTINOS[$pendiente->tipo][1];
        if (! $this->queryDestino($pendiente)->where($pk, $idDestino)->exists()) {
            throw ValidationException::withMessages([
                'id_destino' => 'La fila seleccionada no existe o no corresponde al contexto de este valor.',
            ]);
        }

        DB::transaction(function () use ($pendiente, $idDestino): void {
            $this->marcarResuelto($pendiente, $idDestino, 'Asociado a fila existente');
            $this->asignarCodigoSigaSiFalta($pendiente, $idDestino);
        });

        return response()->json([
            'success' => true,
            'message' => 'Valor asociado. Se aplicará a los activos en la próxima sincronización.',
        ]);
    }

    /** Crea una fila NUEVA en el catálogo destino y resuelve el pendiente con ella. */
    public function crear(Request $request, int $id): JsonResponse
    {
        $pendiente = $this->pendienteAbierto($id);

        $idDestino = DB::transaction(function () use ($request, $pendiente) {
            $idNuevo = match ($pendiente->tipo) {
                'CATEGORIA'   => $this->crearCategoria($request),
                'MARCA'       => $this->crearMarca($request),
                'MODELO'      => $this->crearModelo($request, $pendiente),
                'UBICACION'   => $this->crearUbicacion($request, $pendiente),
                'COLABORADOR' => $this->crearColaborador($request),
                'DEPENDENCIA' => $this->crearDependencia($request),
            };

            $this->marcarResuelto($pendiente, $idNuevo, 'Creado como fila nueva');

            return $idNuevo;
        });

        return response()->json([
            'success'    => true,
            'message'    => 'Registro creado en ' . SigaPendiente::TIPO_LABELS[$pendiente->tipo] . ' y asociado. Se aplicará en la próxima sincronización.',
            'id_destino' => $idDestino,
        ]);
    }

    public function ignorar(int $id): JsonResponse
    {
        $pendiente = $this->pendienteAbierto($id);
        $anterior  = $pendiente->estado;

        $pendiente->update([
            'estado'              => 'IGNORADO',
            'id_destino_resuelto' => null,
            'resuelto_por'        => Auth::id(),
            'resuelto_en'         => now(),
        ]);

        AuditoriaCambio::registrar('SIGA_PENDIENTE', $pendiente->id_pendiente, 'ACTUALIZAR',
            ['estado' => $anterior], ['estado' => 'IGNORADO'], "{$pendiente->tipo}: {$pendiente->valor_origen}");

        return response()->json(['success' => true, 'message' => 'Valor marcado como ignorado.']);
    }

    /** Devuelve a PENDIENTE un valor resuelto o ignorado por error (deja de usarse como alias). */
    public function reabrir(int $id): JsonResponse
    {
        $pendiente = SigaPendiente::findOrFail($id);

        if ($pendiente->estado === 'PENDIENTE') {
            return response()->json(['success' => false, 'message' => 'El valor ya está pendiente.'], 422);
        }

        $anterior = ['estado' => $pendiente->estado, 'id_destino_resuelto' => $pendiente->id_destino_resuelto];

        $this->desenlazarCodigoSiga($pendiente);

        $pendiente->update([
            'estado'              => 'PENDIENTE',
            'id_destino_resuelto' => null,
            'resuelto_por'        => null,
            'resuelto_en'         => null,
        ]);

        AuditoriaCambio::registrar('SIGA_PENDIENTE', $pendiente->id_pendiente, 'ACTUALIZAR',
            $anterior, ['estado' => 'PENDIENTE'], "{$pendiente->tipo}: {$pendiente->valor_origen}");

        return response()->json(['success' => true, 'message' => 'Valor reabierto como pendiente.']);
    }

    // ── Helpers ────────────────────────────────────────────────────────

    /** Un pendiente RESUELTO no se vuelve a resolver sin reabrirlo antes. */
    private function pendienteAbierto(int $id): SigaPendiente
    {
        $pendiente = SigaPendiente::findOrFail($id);

        if ($pendiente->estado === 'RESUELTO') {
            abort(response()->json([
                'success' => false,
                'message' => 'Este valor ya está resuelto. Reábrelo si necesitas cambiar su asociación.',
            ], 422));
        }

        return $pendiente;
    }

    private function marcarResuelto(SigaPendiente $pendiente, int $idDestino, string $motivo): void
    {
        $anterior = $pendiente->estado;

        $pendiente->update([
            'estado'              => 'RESUELTO',
            'id_destino_resuelto' => $idDestino,
            'resuelto_por'        => Auth::id(),
            'resuelto_en'         => now(),
        ]);

        AuditoriaCambio::registrar('SIGA_PENDIENTE', $pendiente->id_pendiente, 'ACTUALIZAR',
            ['estado' => $anterior],
            ['estado' => 'RESUELTO', 'tipo' => $pendiente->tipo, 'id_destino' => $idDestino],
            "{$motivo} — {$pendiente->tipo}: {$pendiente->valor_origen}");

        $this->enlazarCodigoSiga($pendiente, $idDestino);
    }

    /**
     * Un pendiente CATEGORIA trae en `contexto` el código de familia del SIGA,
     * uno MARCA el código de marca y uno MODELO el id de la marca: resolverlo
     * enlaza ese código o texto a la fila de GAPTI (siga_familia_categoria,
     * siga_marca, siga_modelo), que es lo que siga:sync consulta primero.
     */
    private function enlazarCodigoSiga(SigaPendiente $pendiente, int $idDestino): void
    {
        if ($pendiente->tipo === 'CATEGORIA' && SigaFamiliaCategoria::esCodigo($pendiente->contexto)) {
            [$grupo, $familia] = explode('-', $pendiente->contexto);
            SigaFamiliaCategoria::updateOrCreate(
                ['codigo_familia' => $pendiente->contexto],
                ['grupo_bien' => $grupo, 'familia_bien' => $familia,
                 'nombre_familia_siga' => $pendiente->valor_origen, 'id_categoria' => $idDestino],
            );
        } elseif ($pendiente->tipo === 'MODELO' && ctype_digit((string) $pendiente->contexto)) {
            SigaModelo::updateOrCreate(
                ['id_marca' => (int) $pendiente->contexto, 'clave' => SigaModelo::clave($pendiente->valor_origen)],
                ['texto_siga' => $pendiente->valor_origen, 'id_modelo' => $idDestino],
            );
        } elseif ($pendiente->tipo === 'MARCA' && SigaMarca::esCodigo($pendiente->contexto)) {
            [$tipo, $marca] = explode('-', $pendiente->contexto);
            SigaMarca::updateOrCreate(
                ['codigo_marca' => $pendiente->contexto],
                ['tipo_marca' => $tipo, 'marca' => (int) $marca, 'sin_dato' => false,
                 'nombre_marca_siga' => $pendiente->valor_origen, 'id_marca' => $idDestino],
            );
        }
    }

    /** Al reabrir, el código deja de apuntar a la fila que se le dio al resolver. */
    private function desenlazarCodigoSiga(SigaPendiente $pendiente): void
    {
        if ($pendiente->id_destino_resuelto === null) {
            return;
        }

        if ($pendiente->tipo === 'CATEGORIA' && SigaFamiliaCategoria::esCodigo($pendiente->contexto)) {
            SigaFamiliaCategoria::where('codigo_familia', $pendiente->contexto)
                ->where('id_categoria', $pendiente->id_destino_resuelto)
                ->update(['id_categoria' => null]);
        } elseif ($pendiente->tipo === 'MODELO' && ctype_digit((string) $pendiente->contexto)) {
            SigaModelo::where('id_marca', (int) $pendiente->contexto)
                ->where('clave', SigaModelo::clave($pendiente->valor_origen))
                ->where('id_modelo', $pendiente->id_destino_resuelto)
                ->update(['id_modelo' => null]);
        } elseif ($pendiente->tipo === 'MARCA' && SigaMarca::esCodigo($pendiente->contexto)) {
            SigaMarca::where('codigo_marca', $pendiente->contexto)
                ->where('id_marca', $pendiente->id_destino_resuelto)
                ->update(['id_marca' => null]);
        }
    }

    /** Código SIGA del ambiente si el pendiente es de ubicación en el formato por código. */
    private function codigoUbicacion(SigaPendiente $pendiente): ?string
    {
        return $pendiente->tipo === 'UBICACION' && SigaCorrespondenceResolver::esCodigoUbicacion($pendiente->contexto)
            ? $pendiente->contexto
            : null;
    }

    /**
     * Al asociar un ambiente de SIGA a una ubicación que aún no tiene código
     * SIGA, se le asigna: así la resolución directa por código la encuentra
     * (y no solo el alias). Si ya tiene otro código, queda solo el alias.
     */
    private function asignarCodigoSigaSiFalta(SigaPendiente $pendiente, int $idUbicacion): void
    {
        $codigo = $this->codigoUbicacion($pendiente);
        if ($codigo === null) {
            return;
        }

        $actualizadas = DB::table('ubicaciones')
            ->where('id_ubicacion', $idUbicacion)
            ->whereNull('codigo_siga')
            ->update(['codigo_siga' => $codigo]);

        if ($actualizadas > 0) {
            AuditoriaCambio::registrar('UBICACION', $idUbicacion, 'ACTUALIZAR',
                ['codigo_siga' => null], ['codigo_siga' => $codigo],
                "Código SIGA asignado desde pendientes SIGA: {$pendiente->valor_origen}");
        }
    }

    /** Query base de la tabla destino con columnas normalizadas (id, texto) y acotada por contexto. */
    private function queryDestino(SigaPendiente $pendiente)
    {
        if ($pendiente->tipo === 'UBICACION') {
            return $this->queryUbicaciones($pendiente);
        }

        [$tabla, $pk, $columnaTexto, $columnaContexto] = self::DESTINOS[$pendiente->tipo];

        $texto = $pendiente->tipo === 'COLABORADOR'
            ? DB::raw("CONCAT(nro_documento, ' — ', CONCAT_WS(' ', per_nombre, per_apepat, per_apemat)) AS texto")
            : DB::raw("{$columnaTexto} AS texto");

        return DB::table($tabla)
            ->select("{$pk} as id", $texto)
            ->when($columnaContexto && $pendiente->contexto !== null,
                fn ($q) => $q->where($columnaContexto, (int) $pendiente->contexto))
            ->orderBy($pendiente->tipo === 'COLABORADOR' ? 'per_apepat' : $columnaTexto);
    }

    /**
     * Ubicaciones de todas las sedes, como "nombre — sede · SIGA código".
     * Primero las que ya tienen el código del pendiente (o, en el formato
     * anterior, las de la sede del contexto).
     */
    private function queryUbicaciones(SigaPendiente $pendiente)
    {
        $codigo = $this->codigoUbicacion($pendiente);

        $query = DB::table('ubicaciones')
            ->join('sedes', 'sedes.id_sede', '=', 'ubicaciones.id_sede')
            ->where('ubicaciones.estado', 'ACTIVO')
            ->select('ubicaciones.id_ubicacion as id', DB::raw(
                "CONCAT(ubicaciones.nombre, ' — ', sedes.nombre_sede, IFNULL(CONCAT(' · SIGA ', ubicaciones.codigo_siga), '')) AS texto"
            ));

        if ($codigo !== null) {
            $query->orderByRaw('ubicaciones.codigo_siga <=> ? DESC', [$codigo]);
        } elseif ($pendiente->contexto !== null) {
            $query->orderByRaw('ubicaciones.id_sede = ? DESC', [(int) $pendiente->contexto]);
        }

        return $query->orderBy('ubicaciones.nombre')->orderBy('sedes.nombre_sede');
    }

    /** [id => texto] de las filas destino de un tipo (para mostrar a qué quedó asociado). */
    private function etiquetasDestino(string $tipo, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        if ($tipo === 'UBICACION') {
            return DB::table('ubicaciones')
                ->join('sedes', 'sedes.id_sede', '=', 'ubicaciones.id_sede')
                ->whereIn('ubicaciones.id_ubicacion', $ids)
                ->select('ubicaciones.id_ubicacion as id', DB::raw("CONCAT(ubicaciones.nombre, ' — ', sedes.nombre_sede) AS texto"))
                ->pluck('texto', 'id')
                ->all();
        }

        [$tabla, $pk, $columnaTexto] = self::DESTINOS[$tipo];

        $texto = $tipo === 'COLABORADOR'
            ? DB::raw("CONCAT(nro_documento, ' — ', CONCAT_WS(' ', per_nombre, per_apepat, per_apemat)) AS texto")
            : DB::raw("{$columnaTexto} AS texto");

        return DB::table($tabla)->whereIn($pk, $ids)->select("{$pk} as id", $texto)->pluck('texto', 'id')->all();
    }

    private function crearCategoria(Request $request): int
    {
        $request->validate([
            'nombre'                 => 'required|string|max:150|unique:categoria_activo,nombre',
            'icono'                  => ['nullable', 'string', Rule::in(CategoriaActivo::ICONOS)],
            'requiere_ficha_tecnica' => 'nullable|boolean',
        ], [
            'nombre.required' => 'El nombre de la categoría es obligatorio.',
            'nombre.unique'   => 'Ya existe una categoría con ese nombre: asócialo a ella en lugar de crearla.',
            'icono.in'        => 'El ícono seleccionado no es válido.',
        ]);

        return CategoriaActivo::create([
            'nombre'                 => strtoupper(trim($request->nombre)),
            'icono'                  => $request->icono ?: 'bx-package',
            'requiere_ficha_tecnica' => $request->boolean('requiere_ficha_tecnica'),
            'estado'                 => 'ACTIVO',
        ])->id_categoria;
    }

    private function crearMarca(Request $request): int
    {
        $request->validate([
            'nombre' => 'required|string|max:100|unique:marca,nombre',
        ], [
            'nombre.required' => 'El nombre de la marca es obligatorio.',
            'nombre.unique'   => 'Ya existe una marca con ese nombre: asócialo a ella en lugar de crearla.',
        ]);

        return Marca::create([
            'nombre' => strtoupper(trim($request->nombre)),
            'estado' => 'ACTIVO',
        ])->id_marca;
    }

    private function crearModelo(Request $request, SigaPendiente $pendiente): int
    {
        $idMarca = (int) $pendiente->contexto;

        if (! Marca::whereKey($idMarca)->exists()) {
            throw ValidationException::withMessages(['nombre' => 'La marca de este modelo ya no existe en GAPTI.']);
        }

        $request->validate([
            'id_categoria' => 'nullable|integer|exists:categoria_activo,id_categoria',
            'nombre'       => [
                'required', 'string', 'max:150',
                // Único por marca: la categoría del modelo es solo una sugerencia.
                Rule::unique('modelo')->where('id_marca', $idMarca),
            ],
            'descripcion'  => 'nullable|string|max:255',
        ], [
            'nombre.required' => 'El nombre del modelo es obligatorio.',
            'nombre.unique'   => 'Ya existe ese modelo para esta marca: asócialo en lugar de crearlo.',
        ]);

        return Modelo::create([
            'id_marca'     => $idMarca,
            'id_categoria' => $request->id_categoria ?: null,
            'nombre'       => strtoupper(trim($request->nombre)),
            'descripcion'  => $request->descripcion ? trim($request->descripcion) : null,
            'estado'       => 'ACTIVO',
        ])->id_modelo;
    }

    /**
     * La sede la elige el usuario: el ambiente de SIGA no trae sede (en el
     * formato anterior, el contexto la sugiere si no se envía). La ubicación
     * nueva recibe el código SIGA del pendiente.
     */
    private function crearUbicacion(Request $request, SigaPendiente $pendiente): int
    {
        $codigo = $this->codigoUbicacion($pendiente);

        if ($codigo === null && ! $request->filled('id_sede') && $pendiente->contexto !== null) {
            $request->merge(['id_sede' => (int) $pendiente->contexto]);
        }

        $request->validate([
            'id_sede' => ['required', 'integer', Rule::exists('sedes', 'id_sede')->where('estado', 'ACTIVO')],
            'nombre'  => 'required|string|max:150',
            'tipo'    => ['required', Rule::in(Ubicacion::TIPOS)],
            'codigo'  => 'nullable|string|max:50',
        ], [
            'id_sede.required' => 'Elige la sede de la ubicación.',
            'id_sede.exists'   => 'La sede elegida no existe o está inactiva.',
            'nombre.required'  => 'El nombre de la ubicación es obligatorio.',
            'tipo.required'    => 'El tipo es obligatorio.',
            'tipo.in'          => 'Tipo de ubicación no válido.',
        ]);

        return Ubicacion::create([
            'id_sede'     => (int) $request->id_sede,
            'nombre'      => trim($request->nombre),
            'tipo'        => $request->tipo,
            'codigo'      => $request->codigo ?: null,
            'codigo_siga' => $codigo,
            'estado'      => 'ACTIVO',
        ])->id_ubicacion;
    }

    private function crearColaborador(Request $request): int
    {
        $request->validate([
            'nro_documento'    => 'required|string|max:20|unique:colaboradores,nro_documento',
            'per_nombre'       => 'required|string|max:100',
            'per_apepat'       => 'required|string|max:100',
            'per_apemat'       => 'nullable|string|max:100',
            'tipo_colaborador' => ['required', Rule::in(Colaborador::TIPOS)],
            'cargo'            => 'nullable|string|max:100',
        ], [
            'nro_documento.required' => 'El documento es obligatorio.',
            'nro_documento.unique'   => 'Ya existe un colaborador con ese documento: asócialo en lugar de crearlo.',
            'per_nombre.required'    => 'Los nombres son obligatorios.',
            'per_apepat.required'    => 'El apellido paterno es obligatorio.',
            'tipo_colaborador.in'    => 'Condición laboral no válida.',
        ]);

        return Colaborador::create([
            'nro_documento'    => trim($request->nro_documento),
            'per_nombre'       => mb_strtoupper(trim($request->per_nombre)),
            'per_apepat'       => mb_strtoupper(trim($request->per_apepat)),
            'per_apemat'       => $request->per_apemat ? mb_strtoupper(trim($request->per_apemat)) : null,
            'tipo_colaborador' => $request->tipo_colaborador,
            'cargo'            => $request->cargo ?: null,
            'estado'           => 'ACTIVO',
        ])->id_colaborador;
    }

    private function crearDependencia(Request $request): int
    {
        $request->validate([
            'nombre' => 'required|string|max:150|unique:dependencias,nombre_dependencia',
        ], [
            'nombre.required' => 'El nombre de la dependencia es obligatorio.',
            'nombre.unique'   => 'Ya existe una dependencia con ese nombre: asócialo a ella en lugar de crearla.',
        ]);

        return Dependencia::create([
            'nombre_dependencia' => strtoupper(trim($request->nombre)),
            'estado'             => 'ACTIVO',
        ])->id_dependencia;
    }
}
