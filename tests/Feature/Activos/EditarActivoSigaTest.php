<?php

namespace Tests\Feature\Activos;

use App\Models\Activo;
use App\Support\NumeroSerie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * El formulario de edición acepta los activos traídos de SIGA tal como
 * llegan (diagnóstico 2026-11-30, §4.2 y §5): sin código interno de origen,
 * con serie "S/S" o repetida y sin modelo.
 */
class EditarActivoSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->actingAs($this->usuarioConRol('OPERADOR'));
    }

    /** Activo creado por siga:sync a partir de la fila dada. */
    private function activoDeSiga(array $valores = []): Activo
    {
        $fila = $this->filaEspejo($valores);
        DB::table('siga_patrimonio_ti')->insert($fila);
        $this->sincronizar();

        return $this->activoSiga($fila);
    }

    /** Lo que envía el formulario de edición sin tocar nada. */
    private function formulario(Activo $activo, array $cambios = []): array
    {
        return $cambios + [
            'id_modelo' => $activo->id_modelo,
            'id_categoria' => $activo->id_categoria,
            'condicion_actual' => $activo->condicion_actual,
            'codigo_patrimonial' => $activo->codigo_patrimonial,
            'codigo_interno' => $activo->codigo_interno,
            'numero_serie' => $activo->numero_serie,
            'id_responsable_actual' => $activo->id_responsable_actual,
            'id_ubicacion_actual' => $activo->id_ubicacion_actual,
            'codigo_siga' => $activo->codigo_siga,
            'estado_siga' => $activo->estado_siga,
        ];
    }

    private function guardar(Activo $activo, array $cambios = []): TestResponse
    {
        return $this->put(route('activos.update', $activo->id_activo), $this->formulario($activo, $cambios));
    }

    public function test_caso_1_sin_codigo_interno_de_origen_se_guarda_con_el_generado(): void
    {
        $activo = $this->activoDeSiga();
        $this->assertMatchesRegularExpression('/^TI-\d{6}$/', $activo->codigo_interno);

        $this->guardar($activo, ['observaciones' => 'Editado'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('activos.index'));

        $this->assertSame('Editado', $activo->refresh()->observaciones);
    }

    public function test_caso_2_serie_s_s_se_guarda_sin_aviso(): void
    {
        $this->activoDeSiga(['nro_serie' => 'S/S']);
        $activo = $this->activoDeSiga(['nro_serie' => 'S/S']);

        $this->guardar($activo)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success')
            ->assertSessionMissing('warning');
    }

    public function test_una_serie_vacia_de_siga_se_guarda(): void
    {
        $activo = $this->activoDeSiga(['nro_serie' => null]);

        $this->guardar($activo)->assertSessionHasNoErrors();
    }

    public function test_caso_3_serie_repetida_se_guarda_con_aviso_del_otro_activo(): void
    {
        $otro = $this->activoDeSiga(['nro_serie' => 'KIT-123']);
        $activo = $this->activoDeSiga(['nro_serie' => 'kit 123']); // misma serie normalizada

        $this->get(route('activos.edit', $activo->id_activo))
            ->assertOk()
            ->assertSee($otro->codigo_patrimonial);

        $this->guardar($activo)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning', fn (string $aviso) => str_contains($aviso, $otro->codigo_patrimonial));
    }

    public function test_un_activo_manual_con_serie_repetida_sigue_rechazandose(): void
    {
        $this->activoDeSiga(['nro_serie' => 'ABC999']);
        $manual = Activo::create([
            'codigo_patrimonial' => '999999999999',
            'numero_serie' => 'OTRA',
            'id_modelo' => DB::table('modelo')->where('nombre', 'PRODESK 400')->value('id_modelo'),
            'id_categoria' => $this->idCategoria('CPU'),
            'id_responsable_actual' => $this->idColaborador,
            'id_ubicacion_actual' => $this->idUbicacionA,
            'origen_registro' => 'MANUAL',
        ]);

        $this->guardar($manual, ['numero_serie' => 'ABC999'])->assertSessionHasErrors('numero_serie');
        $this->guardar($manual, ['numero_serie' => ''])->assertSessionHasErrors('numero_serie');
    }

    public function test_otros_activos_con_la_misma_serie_ignora_las_no_validas(): void
    {
        $this->activoDeSiga(['nro_serie' => 'S/S']);
        $this->activoDeSiga(['nro_serie' => 'ABC-1']);

        $this->assertCount(0, NumeroSerie::otrosActivosConLaMisma('S/S'));
        $this->assertCount(1, NumeroSerie::otrosActivosConLaMisma('abc 1'));
    }
}
