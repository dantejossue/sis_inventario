<?php

namespace App\Http\Controllers;

use App\Models\Activo;
use App\Models\OcsEquipo;
use App\Services\Ocs\OcsSincronizador;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Bandeja de equipos de OCS Inventory: qué equipos están vinculados a un
 * activo, cuáles no y por qué, y las acciones para resolverlos. Además, el
 * botón "Actualizar ahora" de la pestaña Técnico de cada activo.
 */
class OcsEquipoController extends Controller
{
    public function index(Request $request)
    {
        $estado = $request->query('estado', 'PENDIENTES');
        $buscar = trim((string) $request->query('q'));

        $conteos = OcsEquipo::select('estado', DB::raw('COUNT(*) as total'))->groupBy('estado')->pluck('total', 'estado');

        $equipos = OcsEquipo::with([
            'activo:id_activo,codigo_patrimonial,codigo_interno,numero_serie,id_categoria',
            'activo.categoria:id_categoria,nombre',
            'activoSugerido:id_activo,codigo_patrimonial,codigo_interno,numero_serie,id_categoria',
            'activoSugerido.categoria:id_categoria,nombre',
        ])
            ->when($estado === 'PENDIENTES', fn ($q) => $q->whereIn('estado', ['SERIE_DISTINTA', 'SIN_VINCULAR']))
            ->when(isset(OcsEquipo::ESTADOS[$estado]), fn ($q) => $q->where('estado', $estado))
            ->when($buscar !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('nombre', 'like', "%{$buscar}%")
                ->orWhere('codigo_patrimonial', 'like', "%{$buscar}%")
                ->orWhere('tag', 'like', "%{$buscar}%")
                ->orWhere('serie', 'like', "%{$buscar}%")
                ->orWhere('ip', 'like', "%{$buscar}%")))
            ->orderByRaw("FIELD(estado, 'SERIE_DISTINTA', 'SIN_VINCULAR', 'VINCULADO', 'IGNORADO')")
            ->orderBy('nombre')
            ->paginate(25)
            ->withQueryString();

        return view('content.ocs.equipos', [
            'equipos'  => $equipos,
            'estado'   => $estado,
            'buscar'   => $buscar,
            'conteos'  => $conteos,
            'ultima'   => OcsSincronizador::ultima(),
            'fuente'   => config('services.ocs.fuente') === 'bd' ? 'Base de OCS' : 'API de OCS',
            'configurado' => config('services.ocs.fuente') === 'bd' || filled(config('services.ocs.url')),
        ]);
    }

    /** "Sincronizar ahora": corrida incremental (o completa) en la misma petición. */
    public function sincronizar(Request $request): RedirectResponse
    {
        @set_time_limit(600);

        try {
            $r = app(OcsSincronizador::class)->ejecutar(auth()->id(), $request->boolean('completa'));
        } catch (RuntimeException $e) {
            return back()->with('error', 'No se pudo sincronizar con OCS: ' . $e->getMessage());
        }

        $texto = $r->total_detectados === 0
            ? 'OCS no tiene inventarios nuevos desde la última sincronización.'
            : "Revisados {$r->total_detectados} equipos: {$r->total_vinculados} vinculados ({$r->total_actualizados} fichas con cambios), "
              . "{$r->total_con_diferencias} con serie distinta y {$r->total_sin_vincular} sin vincular.";

        return back()->with($r->total_errores ? 'warning' : 'success', $texto . ($r->total_errores ? " {$r->total_errores} con error: revisa el registro." : ''));
    }

    /** Activos para el buscador del modal "Vincular" (select2). */
    public function buscarActivos(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));

        $activos = Activo::with('categoria:id_categoria,nombre')
            ->where('situacion_actual', '!=', 'DADO_DE_BAJA')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x
                ->where('codigo_patrimonial', 'like', "%{$q}%")
                ->orWhere('codigo_interno', 'like', "%{$q}%")
                ->orWhere('numero_serie', 'like', "%{$q}%")))
            ->orderBy('codigo_patrimonial')
            ->limit(30)
            ->get(['id_activo', 'codigo_patrimonial', 'codigo_interno', 'numero_serie', 'id_categoria']);

        $vinculados = OcsEquipo::whereIn('id_activo', $activos->pluck('id_activo'))->pluck('nombre', 'id_activo');

        return response()->json(['results' => $activos->map(fn ($a) => [
            'id'       => $a->id_activo,
            'text'     => trim(($a->codigo_patrimonial ?: $a->codigo_interno) . ' · ' . ($a->categoria?->nombre ?? 'Sin categoría') . ' · Serie ' . ($a->numero_serie ?: '—')),
            'disabled' => isset($vinculados[$a->id_activo]),
            'aviso'    => isset($vinculados[$a->id_activo]) ? 'Ya vinculado a ' . $vinculados[$a->id_activo] : null,
        ])]);
    }

    public function vincular(Request $request, int $id): RedirectResponse
    {
        $request->validate(['id_activo' => 'required|integer|exists:activo,id_activo'], [
            'id_activo.required' => 'Elige el activo al que corresponde este equipo.',
        ]);

        $equipo = OcsEquipo::findOrFail($id);
        $activo = Activo::findOrFail((int) $request->id_activo);

        try {
            app(OcsSincronizador::class)->vincularManual($equipo, $activo);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "«{$equipo->nombre}» quedó vinculado a {$activo->codigo_patrimonial} y su ficha técnica se actualizó con OCS.");
    }

    public function desvincular(int $id): RedirectResponse
    {
        $equipo = OcsEquipo::findOrFail($id);
        (new OcsSincronizador($this->fuenteNula()))->desvincular($equipo);

        return back()->with('success', "«{$equipo->nombre}» se desvinculó. Los datos de la ficha se conservan y vuelven a ser editables.");
    }

    public function ignorar(int $id): RedirectResponse
    {
        $equipo = OcsEquipo::findOrFail($id);
        (new OcsSincronizador($this->fuenteNula()))->ignorar($equipo);

        return back()->with('success', "«{$equipo->nombre}» quedó ignorado: no se pedirá vincularlo.");
    }

    /** Devuelve el equipo a las reglas automáticas (código patrimonial + serie). */
    public function reevaluar(int $id): RedirectResponse
    {
        $equipo = OcsEquipo::findOrFail($id);

        try {
            $equipo = app(OcsSincronizador::class)->reevaluar($equipo) ?? $equipo;
        } catch (RuntimeException $e) {
            return back()->with('error', 'No se pudo consultar OCS: ' . $e->getMessage());
        }

        return back()->with('success', "«{$equipo->nombre}»: " . (OcsEquipo::ESTADOS[$equipo->estado] ?? $equipo->estado) . ($equipo->motivo ? " — {$equipo->motivo}" : '.'));
    }

    /** Botón "Actualizar ahora" de la pestaña Técnico: vuelve a leer ese equipo en OCS. */
    public function actualizarActivo(int $id): RedirectResponse
    {
        $equipo = OcsEquipo::where('id_activo', $id)->firstOrFail();
        $volver = route('activos.ver', $id) . '#tab-tecnico';

        try {
            $equipo = app(OcsSincronizador::class)->sincronizarEquipo($equipo->ocs_id);
        } catch (RuntimeException $e) {
            return redirect()->to($volver)->with('error', 'No se pudo consultar OCS: ' . $e->getMessage());
        }

        $mensaje = match (true) {
            $equipo === null                 => 'El equipo ya no existe en OCS.',
            $equipo->id_activo !== $id       => 'OCS ahora identifica este equipo con otro activo: ' . ($equipo->motivo ?? 'revisa la bandeja de OCS.'),
            default                          => 'Datos de OCS actualizados (último inventario: ' . ($equipo->ultimo_inventario?->format('d/m/Y H:i') ?? '—') . ').',
        };

        return redirect()->to($volver)->with('seccion_tecnica', 'resumen')->with('ficha_ok', $mensaje);
    }

    /** Desvincular e ignorar no consultan OCS: no hace falta que la API esté configurada. */
    private function fuenteNula(): \App\Services\Ocs\FuenteOcs
    {
        return new class implements \App\Services\Ocs\FuenteOcs {
            public function idsDesde(?int $desdeUnix): array { return []; }
            public function equipo(int $ocsId): ?array { return null; }
            public function nombre(): string { return 'ninguna'; }
        };
    }
}
