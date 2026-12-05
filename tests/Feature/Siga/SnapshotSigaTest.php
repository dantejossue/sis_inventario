<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Un valor de SIGA que GAPTI no puede resolver no borra la línea base del
 * snapshot, y un campo sin línea base no genera conflictos falsos (§3.4 del
 * diagnóstico 2026-11-30).
 */
class SnapshotSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
    }

    public function test_una_ubicacion_sin_resolver_no_cambia_el_snapshot_ni_genera_conflicto(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_ubicacion_actual, 'Bien nuevo: por ubicar.');
        $this->assertSame($this->idUbicacionA, $this->snapshotDe($activo)->id_ubicacion_siga);

        // SIGA mueve el bien a un ambiente que GAPTI todavía no conoce.
        $this->cargarEspejo($this->ambiente('999-9', 'AMBIENTE NUEVO SIN CORRESPONDENCIA') + $fila);
        $resultado = $this->sincronizar();

        $activo->refresh();
        $snapshot = $this->snapshotDe($activo);
        $this->assertSame($this->idUbicacionA, $snapshot->id_ubicacion_siga, 'La línea base no debe pasar a NULL.');
        $this->assertStringContainsString('AMBIENTE NUEVO SIN CORRESPONDENCIA', $snapshot->raw_siga, 'raw_siga guarda lo que SIGA trajo.');
        $this->assertNull($activo->id_ubicacion_actual);
        $this->assertNotSame('PENDIENTE_ACTUALIZACION', $activo->estado_siga);
        $this->assertSame(0, $resultado['activos_marcados_pendiente']);
        $this->assertTrue(
            DB::table('siga_pendientes')->where('tipo', 'UBICACION')->where('valor_origen', 'AMBIENTE NUEVO SIN CORRESPONDENCIA')->exists(),
            'El valor sin resolver sigue quedando como pendiente.',
        );
    }

    public function test_cuando_vuelve_un_valor_resoluble_distinto_queda_como_referencia_sin_tocar_gapti(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->cargarEspejo($this->ambiente('999-9', 'AMBIENTE NUEVO SIN CORRESPONDENCIA') + $fila);
        $this->sincronizar();

        // SIGA termina en OFICINA B: queda como referencia, el bien no se mueve.
        $this->cargarEspejo($this->ambiente('100-2', 'OFICINA B') + $fila);
        $resultado = $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_ubicacion_actual);
        $this->assertSame($this->idUbicacionB, $this->snapshotDe($activo)->id_ubicacion_siga);
        $this->assertNotSame('PENDIENTE_ACTUALIZACION', $activo->estado_siga);
        $this->assertSame(0, $resultado['activos_marcados_pendiente']);
    }

    public function test_un_conflicto_real_se_sigue_detectando(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        // GAPTI registra el equipo como malo y SIGA lo pasa a regular.
        $activo = $this->activoSiga($fila);
        DB::table('activo')->where('id_activo', $activo->id_activo)->update(['condicion_actual' => 'MALO']);
        $this->cargarEspejo(['estado_conserv' => '2'] + $fila);
        $resultado = $this->sincronizar();

        $activo->refresh();
        $this->assertSame('PENDIENTE_ACTUALIZACION', $activo->estado_siga);
        $this->assertSame('MALO', $activo->condicion_actual, 'En conflicto no se pisa GAPTI.');
        $this->assertSame(1, $resultado['activos_marcados_pendiente']);
    }

    public function test_un_snapshot_heredado_en_null_no_genera_conflicto(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        // Snapshot sin línea base de condición (como los heredados de versiones viejas).
        $activo = $this->activoSiga($fila);
        DB::table('siga_asset_snapshots')->where('id_activo', $activo->id_activo)->update(['condicion_actual_siga' => null]);

        // SIGA trae una condición distinta a la que tiene GAPTI.
        $this->cargarEspejo(['estado_conserv' => '2'] + $fila);
        $resultado = $this->sincronizar();

        $activo->refresh();
        $this->assertSame('BUENO', $activo->condicion_actual, 'Sin línea base se respeta GAPTI.');
        $this->assertNotSame('PENDIENTE_ACTUALIZACION', $activo->estado_siga);
        $this->assertSame(0, $resultado['activos_marcados_pendiente']);
        $this->assertSame('REGULAR', $this->snapshotDe($activo)->condicion_actual_siga, 'El valor de SIGA queda como nueva línea base.');
    }

    public function test_un_responsable_sin_resolver_no_cambia_el_snapshot(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame($this->idColaborador, $activo->id_responsable_actual);

        // DNI que no está en colaboradores.
        $this->cargarEspejo(['empleado_final' => '99999999'] + $fila);
        $resultado = $this->sincronizar();

        $activo->refresh();
        $this->assertSame($this->idColaborador, $this->snapshotDe($activo)->id_responsable_siga);
        $this->assertSame($this->idColaborador, $activo->id_responsable_actual);
        $this->assertNotSame('PENDIENTE_ACTUALIZACION', $activo->estado_siga);
        $this->assertSame(0, $resultado['activos_marcados_pendiente']);
    }
}
