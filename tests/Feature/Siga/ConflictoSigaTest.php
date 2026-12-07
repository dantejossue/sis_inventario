<?php

namespace Tests\Feature\Siga;

use App\Models\Activo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * H3 (conciliación 2026-12-07): un bien en PENDIENTE_ACTUALIZACION se resuelve
 * desde la ficha tomando lo del SIGA o manteniendo GAPTI.
 */
class ConflictoSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private array $fila;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->actingAs($this->usuarioConRol('ADMINISTRADOR'));
    }

    /** GAPTI registra el equipo como malo y SIGA lo pasa a regular: conflicto de condición. */
    private function bienEnConflicto(array $gapti = []): Activo
    {
        $this->fila = $this->filaEspejo();
        $this->cargarEspejo($this->fila);
        $this->sincronizar();
        $activo = $this->activoSiga($this->fila);

        DB::table('activo')->where('id_activo', $activo->id_activo)->update(['condicion_actual' => 'MALO'] + $gapti);
        $this->cargarEspejo(['estado_conserv' => '2'] + $this->fila);
        $this->sincronizar();

        $activo->refresh();
        $this->assertSame('PENDIENTE_ACTUALIZACION', $activo->estado_siga);

        return $activo;
    }

    public function test_la_ficha_ofrece_tomar_lo_del_siga_y_mantener_gapti(): void
    {
        $activo = $this->bienEnConflicto();

        $this->get(route('activos.ver', $activo->id_activo))
            ->assertOk()
            ->assertSee('Tomar condición del SIGA')
            ->assertSee('Mantener GAPTI');
    }

    public function test_tomar_lo_del_siga_cambia_gapti_deja_historial_y_cierra_el_conflicto(): void
    {
        $activo = $this->bienEnConflicto();

        $this->post(route('activos.siga.tomar', $activo->id_activo), ['campo' => 'condicion_actual'])
            ->assertRedirect(route('activos.ver', $activo->id_activo))
            ->assertSessionHas('success');

        $activo->refresh();
        $this->assertSame(['REGULAR', 'REGISTRADO'], [$activo->condicion_actual, $activo->estado_siga]);
        $historial = DB::table('historial_condicion_activo')->where('id_activo', $activo->id_activo)->latest('id_historial')->first();
        $this->assertSame(['MALO', 'REGULAR', 'REGULARIZACION'], [$historial->condicion_anterior, $historial->condicion_nueva, $historial->origen]);
        $this->assertTrue(DB::table('auditoria_cambios')->where('entidad_tipo', 'ACTIVO')->where('entidad_id', $activo->id_activo)
            ->where('motivo', 'like', '%se tomó el valor del SIGA%')->exists());

        $this->sincronizar();
        $this->assertSame('REGISTRADO', $activo->refresh()->estado_siga, 'Ya coinciden: no vuelve el conflicto.');
    }

    public function test_mantener_gapti_quita_el_aviso_hasta_que_el_siga_vuelva_a_cambiar(): void
    {
        $activo = $this->bienEnConflicto();

        $this->post(route('activos.siga.mantener', $activo->id_activo))->assertSessionHas('success');

        $activo->refresh();
        $this->assertSame(['MALO', 'REGISTRADO'], [$activo->condicion_actual, $activo->estado_siga]);
        $this->assertTrue(DB::table('auditoria_cambios')->where('entidad_id', $activo->id_activo)
            ->where('motivo', 'like', '%se mantiene GAPTI (Condición: GAPTI Malo · SIGA Regular)%')->exists());

        // Mismo dato en SIGA: la sincronización respeta la decisión.
        $this->sincronizar();
        $this->assertSame('REGISTRADO', $activo->refresh()->estado_siga);

        // SIGA vuelve a cambiar la condición a otro valor: conflicto de nuevo.
        $this->cargarEspejo(['estado_conserv' => '1'] + $this->fila);
        $this->sincronizar();
        $this->assertSame(['MALO', 'PENDIENTE_ACTUALIZACION'], [$activo->refresh()->condicion_actual, $activo->estado_siga]);
    }

    public function test_con_un_proceso_abierto_no_se_puede_tomar_lo_del_siga(): void
    {
        $activo = $this->bienEnConflicto(['situacion_actual' => 'EN_MANTENIMIENTO']);

        $this->get(route('activos.ver', $activo->id_activo))
            ->assertOk()
            ->assertDontSee('Tomar condición del SIGA')
            ->assertSee('Mantener GAPTI')
            ->assertSee('primero cierra el proceso en curso (en mantenimiento)');

        $this->post(route('activos.siga.tomar', $activo->id_activo), ['campo' => 'condicion_actual'])
            ->assertSessionHas('error');
        $this->assertSame(['MALO', 'PENDIENTE_ACTUALIZACION'], [$activo->refresh()->condicion_actual, $activo->estado_siga]);
    }

    public function test_sin_conflicto_no_cambia_nada(): void
    {
        $this->fila = $this->filaEspejo();
        $this->cargarEspejo($this->fila);
        $this->sincronizar();
        $activo = $this->activoSiga($this->fila);
        $estado = $activo->estado_siga;

        $this->post(route('activos.siga.mantener', $activo->id_activo))->assertSessionHas('error');
        $this->post(route('activos.siga.tomar', $activo->id_activo), ['campo' => 'condicion_actual'])->assertSessionHas('error');
        $this->assertSame($estado, $activo->refresh()->estado_siga);
    }

    public function test_solo_se_aceptan_los_campos_conciliados(): void
    {
        $activo = $this->bienEnConflicto();

        $this->post(route('activos.siga.tomar', $activo->id_activo), ['campo' => 'id_ubicacion_actual'])
            ->assertSessionHasErrors('campo');
        $this->assertSame('MALO', $activo->refresh()->condicion_actual);
    }
}
