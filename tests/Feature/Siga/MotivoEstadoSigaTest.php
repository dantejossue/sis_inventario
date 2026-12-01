<?php

namespace Tests\Feature\Siga;

use App\Models\Activo;
use App\Support\EstadoSiga;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * El Estado SIGA se explica (motivo en la ficha, el formulario y el listado),
 * OBSERVADO se rotula "Datos incompletos" y el formulario ya no lo edita.
 */
class MotivoEstadoSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->actingAs($this->usuarioConRol('ADMINISTRADOR'));
    }

    private function activoDeSiga(array $valores = []): Activo
    {
        $fila = $this->filaEspejo($valores);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        return $this->activoSiga($fila);
    }

    public function test_datos_incompletos_dice_que_falta(): void
    {
        $activo = $this->activoDeSiga(['marca_nombre' => 'SIN MARCA', 'modelo' => null]);

        $this->assertSame('OBSERVADO', $activo->estado_siga);
        $this->assertSame('Datos incompletos', EstadoSiga::etiqueta($activo->estado_siga));
        $this->assertStringContainsString('Falta: marca', EstadoSiga::motivo($activo));

        $this->get(route('activos.ver', $activo->id_activo))
            ->assertOk()
            ->assertSee('Datos incompletos')
            ->assertSee('Falta: marca');

        $fila = collect($this->get(route('activos.index'))->viewData('activos'))->firstWhere('id_activo', $activo->id_activo);
        $this->assertSame('Datos incompletos', $fila['estado_siga_nombre']);
        $this->assertStringContainsString('Falta: marca', $fila['estado_siga_motivo']);
    }

    public function test_registrado_no_tiene_motivo(): void
    {
        $activo = $this->activoDeSiga();

        $this->assertSame('REGISTRADO', $activo->estado_siga);
        $this->assertNull(EstadoSiga::motivo($activo));
    }

    public function test_un_conflicto_muestra_que_campo_difiere_y_sus_valores(): void
    {
        $idUbicacionC = $this->crearUbicacion($this->idSedePrincipal, 'OFICINA C', ['codigo_siga' => '100-3']);
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $activo = $this->activoSiga($fila);
        $activo->update(['id_ubicacion_actual' => $idUbicacionC]);
        $this->cargarEspejo($this->ambiente('100-2', 'OFICINA B') + $fila);
        $this->sincronizar();
        $activo->refresh();

        $this->assertSame('PENDIENTE_ACTUALIZACION', $activo->estado_siga);
        $this->get(route('activos.ver', $activo->id_activo))
            ->assertOk()
            ->assertSee('cambiaron de forma distinta: ubicación')
            ->assertSee('Ubicación: GAPTI OFICINA C · SIGA OFICINA B');
    }

    public function test_baja_en_siga_enlaza_a_bajas_de_equipos(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $this->cargarEspejo(['estado' => '2', 'nro_mov_baja' => 99, 'estado_conserv_baja' => '3'] + $fila);
        $this->sincronizar();
        $activo = $this->activoSiga($fila);

        $this->assertSame('BAJA_EN_SIGA', $activo->estado_siga);
        $this->get(route('activos.ver', $activo->id_activo))->assertOk()->assertSee('Ir a Bajas de Equipos');
    }

    public function test_no_encontrado_dice_cuando_se_vio_por_ultima_vez(): void
    {
        $activo = $this->activoDeSiga();
        $activo->update(['estado_siga' => 'NO_ENCONTRADO_EN_SIGA']);
        DB::table('siga_asset_snapshots')->where('id_activo', $activo->id_activo)->update(['sincronizado_en' => '2026-11-20 02:00:00']);
        $snapshot = DB::table('siga_asset_snapshots')->where('id_activo', $activo->id_activo)->first();

        $this->assertStringContainsString('visto por última vez el 20/11/2026', EstadoSiga::motivo($activo->refresh(), $snapshot));
    }

    public function test_el_formulario_no_cambia_el_estado_siga(): void
    {
        $activo = $this->activoDeSiga(['marca_nombre' => 'SIN MARCA', 'modelo' => null]);

        $this->get(route('activos.edit', $activo->id_activo))
            ->assertOk()
            ->assertDontSee('name="estado_siga"', false)
            ->assertSee('Falta: marca');

        $this->put(route('activos.update', $activo->id_activo), [
            'id_categoria' => $activo->id_categoria,
            'condicion_actual' => $activo->condicion_actual,
            'codigo_patrimonial' => $activo->codigo_patrimonial,
            'codigo_interno' => $activo->codigo_interno,
            'id_responsable_actual' => $activo->id_responsable_actual,
            'id_ubicacion_actual' => $activo->id_ubicacion_actual,
            'estado_siga' => 'REGISTRADO',
        ])->assertSessionHasNoErrors();

        $this->assertSame('OBSERVADO', $activo->refresh()->estado_siga);
    }
}
