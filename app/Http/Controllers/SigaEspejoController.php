<?php

namespace App\Http\Controllers;

use App\Models\Activo;
use App\Models\SigaFamiliaCategoria;
use App\Services\Siga\SigaEspejo;
use App\Services\Siga\SigaReglas;
use App\Support\EstadoSiga;
use App\Support\FichaEspejoSiga;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Integración SIGA › Espejo SIGA: la copia de SIGA tal como está, para
 * consultarla sin ir a SIGA y ver cómo la interpretó GAPTI. Solo lectura:
 * nada de aquí cambia un activo (eso lo hace siga:sync).
 */
class SigaEspejoController extends Controller
{
    /** vista => etiqueta de la pestaña. */
    public const VISTAS = [
        'vigentes' => 'Vigentes',
        'bajas' => 'Dados de baja',
        'no_ubicados' => 'No ubicados en inventario',
        'fuera' => 'Fuera de la entidad',
        'sin_activo' => 'Sin activo en GAPTI',
        'todos' => 'Todos',
    ];

    public function index(Request $request)
    {
        $vista = array_key_exists($request->vista, self::VISTAS) ? $request->vista : 'vigentes';
        $buscar = trim((string) $request->q);

        $filas = $this->consulta()
            ->tap(fn ($q) => $this->filtrarVista($q, $vista))
            ->when($buscar !== '', function ($q) use ($buscar) {
                $q->where(function ($q) use ($buscar) {
                    foreach (['e.codigo_activo', 'e.codigo_siga', 'e.nro_serie', 'e.modelo', 'e.marca_nombre', 'e.ubicac_fisica',
                        'e.empleado_final', 'e.empleado_final_nombre', 'e.centro_costo_nombre', 'e.nombre_item'] as $columna) {
                        $q->orWhere($columna, 'like', "%{$buscar}%");
                    }
                });
            })
            ->orderBy('e.codigo_activo')
            ->select([
                'e.codigo_siga', 'e.codigo_activo', 'e.familia_nombre', 'e.nombre_item', 'e.marca_nombre', 'e.modelo',
                'e.nro_serie', 'e.estado', 'e.estado_actual', 'e.estado_conserv_nombre', 'e.flag_ubica', 'e.flag_salida',
                'e.ubicac_fisica', 'e.empleado_final', 'e.empleado_final_nombre', 'e.centro_costo_nombre',
                'a.id_activo', 'a.estado_siga', 'a.deleted_at as activo_eliminado',
            ])
            ->paginate(50)
            ->withQueryString();

        $conteos = [];
        foreach (array_keys(self::VISTAS) as $v) {
            $conteos[$v] = $this->consulta()->tap(fn ($q) => $this->filtrarVista($q, $v))->count();
        }

        return view('content.siga.espejo.index', [
            'filas' => $filas,
            'vista' => $vista,
            'buscar' => $buscar,
            'conteos' => $conteos,
            'extraidoEn' => DB::table(SigaEspejo::TABLA)->max('extraido_en'),
        ]);
    }

    public function ver(string $codigo)
    {
        $fila = DB::table(SigaEspejo::TABLA)->where('codigo_siga', $codigo)->first();
        abort_if($fila === null, 404, 'Ese bien no está en la copia actual de SIGA.');

        $activo = Activo::withTrashed()
            ->with(['categoria', 'marca', 'modelo', 'ubicacion.sede', 'responsable'])
            ->where('codigo_siga', $codigo)
            ->first();
        $snapshot = $activo ? DB::table('siga_asset_snapshots')->where('id_activo', $activo->id_activo)->first() : null;

        return view('content.siga.espejo.ver', [
            'fila' => $fila,
            'grupos' => FichaEspejoSiga::grupos($fila),
            'activo' => $activo,
            // Lo que las reglas de GAPTI sacan de esta fila (lo mismo que usa siga:sync).
            'interpretacion' => [
                'categoria' => $this->categoriaDeFamilia($fila),
                'condicion' => Activo::CONDICION_LABELS[SigaReglas::condicion($fila)] ?? 'Sin dato',
                'situacion' => Activo::SITUACION_LABELS[SigaReglas::situacion($fila)] ?? SigaReglas::situacion($fila),
            ],
            'motivoEstado' => $activo ? EstadoSiga::motivo($activo, $snapshot) : null,
        ]);
    }

    /** Categoría que siga:sync le asigna por su familia (siga_familia_categoria). */
    private function categoriaDeFamilia(object $fila): string
    {
        $codigo = SigaFamiliaCategoria::codigo($fila->grupo_bien, $fila->familia_bien);
        $nombre = $codigo === null ? null : SigaFamiliaCategoria::query()
            ->join('categoria_activo as c', 'c.id_categoria', '=', 'siga_familia_categoria.id_categoria')
            ->where('codigo_familia', $codigo)
            ->value('c.nombre');

        return $nombre ?? 'Sin categoría (familia ' . ($codigo ?? 'sin código') . ' pendiente de enlazar)';
    }

    /** Espejo + el activo de GAPTI con ese código SIGA (si lo hay, aunque esté dado de baja). */
    private function consulta()
    {
        return DB::table(SigaEspejo::TABLA . ' as e')
            ->leftJoin('activo as a', 'a.codigo_siga', '=', 'e.codigo_siga');
    }

    private function filtrarVista($q, string $vista): void
    {
        match ($vista) {
            'vigentes' => $q->where('e.estado', '1'),
            'bajas' => $q->where('e.estado', '2'),
            'no_ubicados' => $q->where('e.estado', '1')->where('e.flag_ubica', '0'),
            'fuera' => $q->where('e.flag_salida', 'S'),
            'sin_activo' => $q->whereNull('a.id_activo'),
            'todos' => null,
        };
    }
}
