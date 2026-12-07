<?php

namespace App\Http\Controllers;

use App\Models\Activo;
use App\Models\AuditoriaCambio;
use App\Services\Siga\SigaSyncService;
use App\Support\EstadoSiga;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Resuelve desde la ficha un bien en PENDIENTE_ACTUALIZACION (GAPTI y SIGA
 * cambiaron la condición o la situación de forma distinta). Sin esto el
 * conflicto solo se limpiaba cuando los dos volvían a coincidir.
 *
 * - Tomar lo del SIGA: GAPTI pasa al valor que trae SIGA hoy (snapshot). La
 *   condición queda en el historial como regularización.
 * - Mantener GAPTI: se acepta la diferencia. El snapshot ya guarda lo que SIGA
 *   trae hoy, así que la próxima sincronización lo ve como "solo GAPTI se
 *   movió" y no vuelve a marcar conflicto, salvo que SIGA cambie otra vez.
 */
class ConflictoSigaController extends Controller
{
    /**
     * Situaciones de GAPTI sin un proceso abierto (préstamo, mantenimiento,
     * proveedor, baja): solo desde ellas se puede tomar lo del SIGA, para no
     * dejar un proceso a medias con una situación que no le corresponde.
     */
    public const SITUACIONES_LIBRES = ['EN_USO', 'DISPONIBLE'];

    public function tomarSiga(Request $request, int $id): RedirectResponse
    {
        $campo = $request->validate([
            'campo' => ['required', Rule::in(array_keys(SigaSyncService::CAMPOS_CONCILIADOS))],
        ])['campo'];

        return DB::transaction(function () use ($id, $campo): RedirectResponse {
            [$activo, $snapshot] = $this->activoEnConflicto($id);
            if ($snapshot === null) {
                return $this->error($activo, 'El bien ya no tiene un conflicto con SIGA.');
            }

            if (! in_array($activo->situacion_actual, self::SITUACIONES_LIBRES, true)) {
                return $this->error($activo, 'El bien está ' . mb_strtolower($activo->situacionLabel())
                    . ': cierra primero ese proceso, o mantén lo de GAPTI.');
            }

            $valorSiga = $snapshot->{SigaSyncService::CAMPOS_CONCILIADOS[$campo]};
            if ($valorSiga === null || $valorSiga == $activo->{$campo} || $valorSiga === 'DADO_DE_BAJA') {
                return $this->error($activo, 'Ese dato ya no tiene una diferencia que se pueda tomar del SIGA.');
            }

            $anterior = ['estado_siga' => $activo->estado_siga, $campo => $activo->{$campo}];
            $activo->{$campo} = $valorSiga;
            if ($campo === 'condicion_actual') {
                $activo->marcarOrigenCondicion('REGULARIZACION', null, null, 'Conflicto con SIGA: se tomó el valor del SIGA');
            }
            if (EstadoSiga::diferencias($activo, $snapshot) === []) {
                $activo->estado_siga = $this->estadoSinConflicto($activo);
            }
            $activo->save();

            AuditoriaCambio::registrar('ACTIVO', $activo->id_activo, 'ACTUALIZAR', $anterior,
                ['estado_siga' => $activo->estado_siga, $campo => $valorSiga],
                'Conflicto con SIGA resuelto: se tomó el valor del SIGA');

            return redirect()->route('activos.ver', $activo->id_activo)
                ->with('success', 'Se tomó el valor del SIGA.'
                    . ($activo->estado_siga === 'PENDIENTE_ACTUALIZACION' ? ' Queda otra diferencia por resolver.' : ''));
        });
    }

    public function mantenerGapti(int $id): RedirectResponse
    {
        return DB::transaction(function () use ($id): RedirectResponse {
            [$activo, $snapshot] = $this->activoEnConflicto($id);
            if ($snapshot === null) {
                return $this->error($activo, 'El bien ya no tiene un conflicto con SIGA.');
            }

            $diferencias = EstadoSiga::diferencias($activo, $snapshot);
            $activo->estado_siga = $this->estadoSinConflicto($activo);
            $activo->save();

            AuditoriaCambio::registrar('ACTIVO', $activo->id_activo, 'ACTUALIZAR',
                ['estado_siga' => 'PENDIENTE_ACTUALIZACION'],
                ['estado_siga' => $activo->estado_siga],
                'Conflicto con SIGA resuelto: se mantiene GAPTI ('
                . implode('; ', array_map(fn ($d) => "{$d['campo']}: GAPTI {$d['gapti']} · SIGA {$d['siga']}", $diferencias)) . ')');

            return redirect()->route('activos.ver', $activo->id_activo)
                ->with('success', 'Se mantiene lo de GAPTI. Si el SIGA vuelve a cambiar ese dato, se marcará de nuevo.');
        });
    }

    /**
     * H1: el aviso de que SIGA cambió la categoría, la marca o el modelo se
     * quita. GAPTI no cambia; si SIGA vuelve a cambiar ese dato, avisa de nuevo.
     */
    public function catalogoRevisado(int $id): RedirectResponse
    {
        $activo = Activo::findOrFail($id);
        $snapshot = DB::table('siga_asset_snapshots')->where('id_activo', $id)->first();
        $diferencias = EstadoSiga::diferenciasCatalogo($activo, $snapshot);

        if ($diferencias === []) {
            return $this->error($activo, 'El bien ya no tiene cambios de catálogo del SIGA por revisar.');
        }

        DB::table('siga_asset_snapshots')->where('id_activo', $id)->update(['aviso_catalogo' => null]);

        AuditoriaCambio::registrar('ACTIVO', $activo->id_activo, 'ACTUALIZAR',
            ['aviso_catalogo' => $snapshot->aviso_catalogo], ['aviso_catalogo' => null],
            'Cambio de catálogo del SIGA revisado, se mantiene GAPTI ('
            . implode('; ', array_map(fn ($d) => "{$d['campo']}: GAPTI {$d['gapti']} · SIGA {$d['siga']}", $diferencias)) . ')');

        return redirect()->route('activos.ver', $activo->id_activo)
            ->with('success', 'Aviso revisado. Si el SIGA vuelve a cambiar ese dato, avisará de nuevo.');
    }

    /** @return array{0: Activo, 1: ?object} snapshot null si el bien ya no está en conflicto */
    private function activoEnConflicto(int $id): array
    {
        $activo = Activo::lockForUpdate()->findOrFail($id);
        $snapshot = $activo->estado_siga === 'PENDIENTE_ACTUALIZACION'
            ? DB::table('siga_asset_snapshots')->where('id_activo', $id)->first()
            : null;

        return [$activo, $snapshot];
    }

    private function estadoSinConflicto(Activo $activo): string
    {
        return SigaSyncService::estadoCatalogos($activo->id_categoria, $activo->id_marca, $activo->situacion_actual);
    }

    private function error(Activo $activo, string $mensaje): RedirectResponse
    {
        return redirect()->route('activos.ver', $activo->id_activo)->with('error', $mensaje);
    }
}
