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
use App\Services\Siga\SigaCorrespondenceResolver;
use App\Services\Siga\SigaEspejo;
use App\Services\Siga\SigaExtractor;
use Illuminate\Http\JsonResponse;
use App\Support\FichaTecnica\PerfilTecnico;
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
 * Ubicaciones: desde la F4 (2026-12-06) siga:sync ya no genera pendientes de
 * ubicación; la ubicación del SIGA es solo referencia. Los que quedaron de
 * antes no se muestran ni se pueden resolver aquí.
 */
class SigaPendienteController extends Controller
{
    /** Tabla destino por tipo: [tabla, pk, columna de texto, columna que acota por `contexto`]. */
    private const DESTINOS = [
        'CATEGORIA'   => ['categoria_activo', 'id_categoria', 'nombre', null],
        'MARCA'       => ['marca', 'id_marca', 'nombre', null],
        'MODELO'      => ['modelo', 'id_modelo', 'nombre', 'id_marca'],
        'COLABORADOR' => ['colaboradores', 'id_colaborador', null, null],
        'DEPENDENCIA' => ['dependencias', 'id_dependencia', 'nombre_dependencia', null],
    ];

    public function index(Request $request)
    {
        $tipo   = in_array($request->tipo, SigaPendiente::TIPOS, true) ? $request->tipo : null;
        $estado = $request->input('estado', 'PENDIENTE');
        $estado = in_array($estado, SigaPendiente::ESTADOS, true) ? $estado : null; // null = todos
        $buscar = trim((string) $request->q);

        // Los pendientes de ubicación ya no se generan (F4): la ubicación del SIGA es solo referencia.
        $pendientes = SigaPendiente::with('resueltoPor.colaborador')
            ->where('tipo', '<>', 'UBICACION')
            ->when($tipo, fn ($q) => $q->where('tipo', $tipo))
            ->when($estado, fn ($q) => $q->where('estado', $estado))
            ->when($buscar !== '', fn ($q) => $q->where('valor_origen', 'like', "%{$buscar}%"))
            ->orderByDesc('veces_visto')
            ->orderBy('id_pendiente')
            ->paginate(50)
            ->withQueryString();

        $conteos = SigaPendiente::query()
            ->where('tipo', '<>', 'UBICACION')
            ->when($tipo, fn ($q) => $q->where('tipo', $tipo))
            ->selectRaw('estado, COUNT(*) AS n')
            ->groupBy('estado')
            ->pluck('n', 'estado');

        $pendientesPorTipo = SigaPendiente::where('estado', 'PENDIENTE')
            ->where('tipo', '<>', 'UBICACION')
            ->selectRaw('tipo, COUNT(*) AS n')
            ->groupBy('tipo')
            ->pluck('n', 'tipo');

        $filas = $pendientes->getCollection();

        // Etiquetas legibles para el contexto (marca del modelo, sede de la ubicación).
        $marcasContexto = Marca::whereIn('id_marca', $filas->where('tipo', 'MODELO')->pluck('contexto')->filter())
            ->pluck('nombre', 'id_marca');

        // Nombre de la fila destino de los ya resueltos, agrupado por tipo.
        $destinos = [];
        foreach ($filas->where('estado', 'RESUELTO')->groupBy('tipo') as $t => $grupo) {
            $destinos[$t] = $this->etiquetasDestino($t, $grupo->pluck('id_destino_resuelto')->filter()->all());
        }

        // Códigos ya enlazados que el SIGA ahora nombra distinto.
        $inactivos = $this->destinosInactivos($filas->where('estado', 'PENDIENTE'));
        $renombres = array_diff_key($this->renombres($filas->where('estado', 'PENDIENTE')), $inactivos);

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
        $familiasFuera = Cache::get(SigaExtractor::CACHE_FAMILIAS_NUEVAS);

        $categorias        = CategoriaActivo::where('estado', 'ACTIVO')->orderBy('nombre')->get(['id_categoria', 'nombre']);
        $iconosCategoria   = CategoriaActivo::ICONOS;
        $tiposColaborador  = Colaborador::TIPOS;

        return view('content.siga.pendientes.index', compact(
            'pendientes', 'conteos', 'pendientesPorTipo', 'tipo', 'estado', 'buscar',
            'marcasContexto', 'destinos', 'renombres', 'inactivos', 'activosPorCodigo', 'ultimaSync', 'espejoExtraidoEn', 'espejoDesactualizado', 'rechazoEspejo', 'familiasFuera',
            'categorias', 'iconosCategoria', 'tiposColaborador'
        ));
    }

    /** Opciones para el Select2 de "asociar a existente", acotadas por tipo y contexto. */
    public function opciones(Request $request, int $id): JsonResponse
    {
        $pendiente = $this->pendienteVisible($id);
        $buscar    = trim((string) $request->q);

        $resultados = $this->queryDestino($pendiente)
            ->when($buscar !== '', function ($q) use ($pendiente, $buscar) {
                if ($pendiente->tipo === 'COLABORADOR') {
                    $q->where(fn ($w) => $w
                        ->where('nro_documento', 'like', "%{$buscar}%")
                        ->orWhereRaw("CONCAT_WS(' ', per_nombre, per_apepat, per_apemat) LIKE ?", ["%{$buscar}%"]));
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

        $pk = self::DESTINOS[$pendiente->tipo][1];
        if (! $this->queryDestino($pendiente)->where($pk, $idDestino)->exists()) {
            throw ValidationException::withMessages([
                'id_destino' => 'La fila seleccionada no existe o no corresponde al contexto de este valor.',
            ]);
        }

        $this->marcarResuelto($pendiente, $idDestino, 'Asociado a fila existente');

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

    /**
     * "Cambió de nombre en el SIGA": el código sigue enlazado a la misma fila
     * de GAPTI; aceptar solo guarda el nombre nuevo del SIGA como referencia
     * (el nombre en GAPTI se cambia, si se quiere, en Catálogos). El pendiente
     * se elimina porque no hay nada que reabrir.
     */
    public function aceptarNombre(int $id): JsonResponse
    {
        $pendiente = $this->pendienteAbierto($id);
        $renombre  = $this->renombres(collect([$pendiente]))[$pendiente->id_pendiente] ?? null;
        if ($renombre === null) {
            return response()->json(['success' => false, 'message' => 'Este valor no es un cambio de nombre de un código ya enlazado.'], 422);
        }

        DB::transaction(function () use ($pendiente, $renombre) {
            if ($pendiente->tipo === 'MARCA') {
                SigaMarca::where('codigo_marca', $pendiente->contexto)->update(['nombre_marca_siga' => $pendiente->valor_origen]);
            } else {
                SigaFamiliaCategoria::where('codigo_familia', $pendiente->contexto)->update(['nombre_familia_siga' => $pendiente->valor_origen]);
            }
            AuditoriaCambio::registrar('SIGA_PENDIENTE', $pendiente->id_pendiente, 'ACTUALIZAR',
                ['nombre_siga' => $renombre['antes']], ['nombre_siga' => $pendiente->valor_origen],
                "{$pendiente->tipo} {$pendiente->contexto}: cambió de nombre en el SIGA (en GAPTI: {$renombre['destino']})");
            $pendiente->delete();
        });

        return response()->json(['success' => true, 'message' => 'Nombre nuevo del SIGA aceptado.']);
    }

    /**
     * Pendientes MARCA / CATEGORIA cuyo código ya está enlazado con otro
     * nombre: id_pendiente => ['antes' => nombre enlazado, 'destino' => fila de GAPTI].
     */
    private function renombres($pendientes): array
    {
        $codigos = fn (string $tipo) => $pendientes->where('tipo', $tipo)->pluck('contexto')->filter()->unique()->all();
        $enlazados = [
            'MARCA' => SigaMarca::whereIn('codigo_marca', $codigos('MARCA'))->whereNotNull('id_marca')
                ->with('marcaGapti:id_marca,nombre')->get()
                ->mapWithKeys(fn ($m) => [$m->codigo_marca => [$m->nombre_marca_siga, $m->marcaGapti?->nombre]]),
            'CATEGORIA' => SigaFamiliaCategoria::whereIn('codigo_familia', $codigos('CATEGORIA'))->whereNotNull('id_categoria')
                ->with('categoria:id_categoria,nombre')->get()
                ->mapWithKeys(fn ($f) => [$f->codigo_familia => [$f->nombre_familia_siga, $f->categoria?->nombre]]),
        ];

        $renombres = [];
        foreach ($pendientes as $p) {
            [$antes, $destino] = $enlazados[$p->tipo][$p->contexto] ?? [null, null];
            if ($antes !== null && SigaCorrespondenceResolver::normalizar($antes) !== SigaCorrespondenceResolver::normalizar($p->valor_origen)) {
                $renombres[$p->id_pendiente] = ['antes' => $antes, 'destino' => $destino];
            }
        }

        return $renombres;
    }

    /** Campo del activo que recibe cada tipo de valor (los que el sync asigna desde un enlace). */
    private const CAMPO_ACTIVO = ['CATEGORIA' => 'id_categoria', 'MARCA' => 'id_marca', 'MODELO' => 'id_modelo'];

    /** Para el modal de «Cambiar asociación»: a qué está asociado hoy y cuántos bienes lo recibieron. */
    public function afectados(int $id): JsonResponse
    {
        $pendiente = $this->pendienteAsociado($id);

        return response()->json([
            'destino' => $this->etiquetasDestino($pendiente->tipo, [$pendiente->id_destino_resuelto])[$pendiente->id_destino_resuelto] ?? null,
            'total'   => $this->bienesAfectados($pendiente)->count(),
        ]);
    }

    /**
     * Corrige una asociación hecha por error: el valor del SIGA pasa a apuntar
     * a otra fila (lo usan los bienes que lleguen) y, si se pide, también se
     * corrigen los bienes que ya recibieron la fila anterior por este valor.
     */
    public function cambiar(Request $request, int $id): JsonResponse
    {
        $pendiente = $this->pendienteAsociado($id);

        $request->validate(
            ['id_destino' => 'required|integer', 'aplicar' => 'boolean'],
            ['id_destino.required' => 'Selecciona la fila de GAPTI a la que corresponde.']
        );

        $idNuevo    = (int) $request->id_destino;
        $idAnterior = (int) $pendiente->id_destino_resuelto;
        $pk         = self::DESTINOS[$pendiente->tipo][1];

        if ($idNuevo === $idAnterior) {
            throw ValidationException::withMessages(['id_destino' => 'Ya está asociado a esa fila.']);
        }
        if (! $this->queryDestino($pendiente)->where($pk, $idNuevo)->exists()) {
            throw ValidationException::withMessages(['id_destino' => 'La fila seleccionada no existe o no corresponde al contexto de este valor.']);
        }

        $corregidos = DB::transaction(function () use ($pendiente, $idNuevo, $idAnterior, $request) {
            $bienes = $request->boolean('aplicar') ? $this->bienesAfectados($pendiente) : collect();

            $this->desenlazarCodigoSiga($pendiente);
            $this->marcarResuelto($pendiente, $idNuevo, "Asociación cambiada (antes #{$idAnterior})");

            $campo = self::CAMPO_ACTIVO[$pendiente->tipo] ?? null;
            foreach ($bienes as $activo) {
                $anterior = [$campo => $activo->{$campo}];
                $activo->{$campo} = $idNuevo;
                // El modelo es de la marca: con otra marca se vuelve a buscar en la próxima sincronización.
                if ($campo === 'id_marca' && $activo->id_modelo !== null) {
                    $anterior['id_modelo'] = $activo->id_modelo;
                    $activo->id_modelo = null;
                }
                $activo->save();

                AuditoriaCambio::registrar('ACTIVO', $activo->id_activo, 'ACTUALIZAR', $anterior, $activo->only(array_keys($anterior)),
                    "Asociación SIGA corregida — {$pendiente->tipo}: {$pendiente->valor_origen}");
            }

            return $bienes->count();
        });

        $message = 'Asociación cambiada.' . match (true) {
            $corregidos === 0 => '',
            $corregidos === 1 => ' Se corrigió 1 bien.',
            default           => " Se corrigieron {$corregidos} bienes.",
        };

        return response()->json(['success' => true, 'message' => $message]);
    }

    /**
     * Bienes que hoy tienen la fila asociada a este valor y lo traen en el
     * SIGA (código de familia o de marca, o texto del modelo en esa marca):
     * los que la recibieron por esta asociación. Un bien al que TI le puso
     * otra fila a mano no aparece.
     */
    private function bienesAfectados(SigaPendiente $pendiente)
    {
        $campo = self::CAMPO_ACTIVO[$pendiente->tipo] ?? null;
        if ($campo === null) {
            return collect();
        }

        $clave = SigaCorrespondenceResolver::normalizar($pendiente->valor_origen);

        return Activo::query()
            ->join('siga_patrimonio_ti as e', 'e.codigo_siga', '=', 'activo.codigo_siga')
            ->where("activo.{$campo}", $pendiente->id_destino_resuelto)
            ->when($pendiente->tipo === 'MODELO', fn ($q) => $q->where('activo.id_marca', (int) $pendiente->contexto))
            ->get(['activo.*', 'e.grupo_bien', 'e.familia_bien', 'e.tipo_marca', 'e.marca', 'e.marca_nombre', 'e.modelo as modelo_siga'])
            ->filter(fn ($a) => match ($pendiente->tipo) {
                'CATEGORIA' => SigaFamiliaCategoria::codigo($a->grupo_bien, $a->familia_bien) === $pendiente->contexto,
                'MARCA'     => $pendiente->contexto !== null
                    ? SigaMarca::codigo($a->tipo_marca, $a->marca) === $pendiente->contexto
                    : SigaCorrespondenceResolver::normalizar($a->marca_nombre) === $clave,
                'MODELO'    => SigaCorrespondenceResolver::normalizar($a->modelo_siga) === $clave,
            })
            ->pluck('id_activo')
            // Se vuelven a leer sin las columnas del espejo, para que save() solo escriba las del activo.
            ->pipe(fn ($ids) => Activo::whereIn('id_activo', $ids)->get());
    }

    /** Solo un valor resuelto con una fila de destino tiene asociación que cambiar. */
    private function pendienteAsociado(int $id): SigaPendiente
    {
        $pendiente = $this->pendienteVisible($id);

        if ($pendiente->estado !== 'RESUELTO' || $pendiente->id_destino_resuelto === null) {
            abort(response()->json(['success' => false, 'message' => 'Este valor no tiene una asociación que cambiar.'], 422));
        }

        return $pendiente;
    }

    /** Devuelve a PENDIENTE un valor resuelto o ignorado por error (deja de usarse como alias). */
    public function reabrir(int $id): JsonResponse
    {
        $pendiente = $this->pendienteVisible($id);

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

    /**
     * Pendientes abiertos porque su código del SIGA apunta a una categoría,
     * marca o modelo desactivado en Catálogos (siga:sync no lo asigna):
     * id_pendiente => nombre de la fila desactivada.
     */
    private function destinosInactivos($pendientes): array
    {
        $porTipo = fn (string $tipo) => $pendientes->where('tipo', $tipo);
        $inactivas = fn (string $modelo, string $pk) => $modelo::where('estado', '<>', 'ACTIVO')->pluck('nombre', $pk);

        $resultado = [];

        if ($porTipo('CATEGORIA')->isNotEmpty()) {
            $categorias = $inactivas(CategoriaActivo::class, 'id_categoria');
            $enlaces = SigaFamiliaCategoria::whereIn('codigo_familia', $porTipo('CATEGORIA')->pluck('contexto')->filter())
                ->whereIn('id_categoria', $categorias->keys())->pluck('id_categoria', 'codigo_familia');
            foreach ($porTipo('CATEGORIA') as $p) {
                if (isset($enlaces[$p->contexto])) {
                    $resultado[$p->id_pendiente] = $categorias[$enlaces[$p->contexto]];
                }
            }
        }

        if ($porTipo('MARCA')->isNotEmpty()) {
            $marcas = $inactivas(Marca::class, 'id_marca');
            $enlaces = SigaMarca::whereIn('codigo_marca', $porTipo('MARCA')->pluck('contexto')->filter())
                ->whereIn('id_marca', $marcas->keys())->pluck('id_marca', 'codigo_marca');
            $porNombre = $marcas->mapWithKeys(fn ($nombre) => [SigaCorrespondenceResolver::normalizar($nombre) => $nombre]);
            foreach ($porTipo('MARCA') as $p) {
                $nombre = $p->contexto !== null
                    ? (isset($enlaces[$p->contexto]) ? $marcas[$enlaces[$p->contexto]] : null)
                    : ($porNombre[SigaCorrespondenceResolver::normalizar($p->valor_origen)] ?? null);
                if ($nombre !== null) {
                    $resultado[$p->id_pendiente] = $nombre;
                }
            }
        }

        if ($porTipo('MODELO')->isNotEmpty()) {
            $modelos = Modelo::where('estado', '<>', 'ACTIVO')
                ->whereIn('id_marca', $porTipo('MODELO')->pluck('contexto')->filter(fn ($c) => ctype_digit((string) $c)))
                ->get(['id_modelo', 'id_marca', 'nombre']);
            $enlaces = SigaModelo::whereIn('id_modelo', $modelos->pluck('id_modelo'))->get(['id_marca', 'clave', 'id_modelo'])
                ->mapWithKeys(fn ($e) => [$e->id_marca . '|' . $e->clave => $e->id_modelo]);
            $porId = $modelos->keyBy('id_modelo');
            $porNombre = $modelos->mapWithKeys(fn ($m) => [$m->id_marca . '|' . SigaCorrespondenceResolver::normalizar($m->nombre) => $m->nombre]);
            foreach ($porTipo('MODELO') as $p) {
                $idEnlazado = $enlaces[$p->contexto . '|' . SigaModelo::clave($p->valor_origen)] ?? null;
                $nombre = $idEnlazado !== null
                    ? $porId[$idEnlazado]->nombre
                    : ($porNombre[$p->contexto . '|' . SigaCorrespondenceResolver::normalizar($p->valor_origen)] ?? null);
                if ($nombre !== null) {
                    $resultado[$p->id_pendiente] = $nombre;
                }
            }
        }

        return $resultado;
    }

    // ── Helpers ────────────────────────────────────────────────────────

    /** Los pendientes de ubicación que quedaron de antes de la F4 no se gestionan aquí. */
    private function pendienteVisible(int $id): SigaPendiente
    {
        return SigaPendiente::where('tipo', '<>', 'UBICACION')->findOrFail($id);
    }

    /** Un pendiente RESUELTO no se vuelve a resolver sin reabrirlo antes. */
    private function pendienteAbierto(int $id): SigaPendiente
    {
        $pendiente = $this->pendienteVisible($id);

        if ($pendiente->estado === 'RESUELTO') {
            abort(response()->json([
                'success' => false,
                'message' => 'Este valor ya está resuelto. Usa «Cambiar asociación» si necesitas corregirlo.',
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

    /** Query base de la tabla destino con columnas normalizadas (id, texto) y acotada por contexto. */
    private function queryDestino(SigaPendiente $pendiente)
    {
        [$tabla, $pk, $columnaTexto, $columnaContexto] = self::DESTINOS[$pendiente->tipo];

        $texto = $pendiente->tipo === 'COLABORADOR'
            ? DB::raw("CONCAT(nro_documento, ' — ', CONCAT_WS(' ', per_nombre, per_apepat, per_apemat)) AS texto")
            : DB::raw("{$columnaTexto} AS texto");

        return DB::table($tabla)
            ->select("{$pk} as id", $texto)
            // Como en el formulario de activos, una fila desactivada no se ofrece.
            ->when(in_array($pendiente->tipo, ['CATEGORIA', 'MARCA', 'MODELO'], true), fn ($q) => $q->where('estado', 'ACTIVO'))
            ->when($columnaContexto && $pendiente->contexto !== null,
                fn ($q) => $q->where($columnaContexto, (int) $pendiente->contexto))
            ->orderBy($pendiente->tipo === 'COLABORADOR' ? 'per_apepat' : $columnaTexto);
    }

    /** [id => texto] de las filas destino de un tipo (para mostrar a qué quedó asociado). */
    private function etiquetasDestino(string $tipo, array $ids): array
    {
        if ($ids === []) {
            return [];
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
            'perfil_tecnico'         => ['nullable', Rule::in(array_keys(PerfilTecnico::PERFILES))],
        ], [
            'nombre.required' => 'El nombre de la categoría es obligatorio.',
            'nombre.unique'   => 'Ya existe una categoría con ese nombre: asócialo a ella en lugar de crearla.',
            'icono.in'        => 'El ícono seleccionado no es válido.',
        ]);

        return CategoriaActivo::create([
            'nombre'                 => strtoupper(trim($request->nombre)),
            'icono'                  => $request->icono ?: 'bx-package',
            'perfil_tecnico'         => $request->input('perfil_tecnico') ?: null,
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
