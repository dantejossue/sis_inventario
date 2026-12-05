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
 * con serie "S/S" o repetida y sin modelo. Fase 2: categoría y marca son
 * del activo y el modelo es opcional.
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
        // La card de ficha técnica viene precargada con lo que ya tiene el activo.
        $ficha = DB::table('activo_tecnico')->where('id_activo', $activo->id_activo)->first();
        $tec = [];
        foreach (['procesador', 'memoria_ram', 'almacenamiento', 'sistema_operativo', 'observaciones_tecnicas'] as $campo) {
            $tec["tec_{$campo}"] = $ficha?->{$campo};
        }

        return $cambios + $tec + [
            'id_marca' => $activo->id_marca,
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

    public function test_un_bien_por_ubicar_se_guarda_sin_ubicacion(): void
    {
        $activo = $this->activoDeSiga();
        $this->assertNull($activo->id_ubicacion_actual);

        $this->guardar($activo, ['observaciones' => 'Serie revisada', 'id_ubicacion_actual' => ''])
            ->assertSessionHasNoErrors();

        $activo->refresh();
        $this->assertSame('Serie revisada', $activo->observaciones);
        $this->assertNull($activo->id_ubicacion_actual);
    }

    public function test_a_un_bien_ya_ubicado_no_se_le_puede_quitar_la_ubicacion(): void
    {
        $activo = $this->activoDeSiga();
        $activo->update(['id_ubicacion_actual' => $this->idUbicacionA]);

        $this->guardar($activo->refresh(), ['id_ubicacion_actual' => ''])
            ->assertSessionHasErrors('id_ubicacion_actual');

        $this->assertSame($this->idUbicacionA, $activo->refresh()->id_ubicacion_actual);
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

    public function test_caso_4_sin_modelo_se_guarda_y_conserva_la_categoria(): void
    {
        // SIGA sin marca: el sync no puede asignar modelo.
        $activo = $this->activoDeSiga(['marca_nombre' => 'S/M', 'modelo' => null]);
        $this->assertNull($activo->id_modelo);
        $idCpu = $this->idCategoria('CPU');
        $this->assertSame($idCpu, $activo->id_categoria);

        $this->guardar($activo, ['id_modelo' => '', 'observaciones' => 'Sin modelo'])
            ->assertSessionHasNoErrors();

        $activo->refresh();
        $this->assertNull($activo->id_modelo);
        $this->assertSame($idCpu, $activo->id_categoria);
        $this->assertSame('Sin modelo', $activo->observaciones);
    }

    public function test_el_modelo_es_opcional_y_se_puede_quitar(): void
    {
        $activo = $this->activoDeSiga();

        $this->guardar($activo, ['id_modelo' => ''])->assertSessionHasNoErrors();

        $activo->refresh();
        $this->assertNull($activo->id_modelo);
        $this->assertSame($this->idMarca('HP'), $activo->id_marca);
    }

    public function test_un_activo_con_marca_no_puede_quedarse_sin_ella(): void
    {
        $activo = $this->activoDeSiga();

        $this->guardar($activo, ['id_marca' => '', 'id_modelo' => ''])->assertSessionHasErrors('id_marca');
    }

    public function test_la_categoria_es_obligatoria(): void
    {
        $activo = $this->activoDeSiga();

        $this->guardar($activo, ['id_categoria' => ''])->assertSessionHasErrors('id_categoria');
    }

    public function test_un_modelo_de_otra_marca_se_rechaza(): void
    {
        $idThinkcentre = DB::table('modelo')->insertGetId(['id_marca' => $this->idMarca('LENOVO'), 'nombre' => 'THINKCENTRE M70']);
        $activo = $this->activoDeSiga();

        $this->guardar($activo, ['id_modelo' => $idThinkcentre])->assertSessionHasErrors('id_modelo');
        $this->assertSame($this->idMarca('HP'), $activo->refresh()->id_marca);
    }

    public function test_al_activo_sin_marca_se_le_puede_poner_marca_y_modelo(): void
    {
        $activo = $this->activoDeSiga(['marca_nombre' => 'S/M', 'modelo' => null]);
        $idProdesk = (int) DB::table('modelo')->where('nombre', 'PRODESK 400')->value('id_modelo');

        $this->guardar($activo, ['id_marca' => $this->idMarca('HP'), 'id_modelo' => $idProdesk])->assertSessionHasNoErrors();

        $activo->refresh();
        $this->assertSame($this->idMarca('HP'), $activo->id_marca);
        $this->assertSame($idProdesk, $activo->id_modelo);
    }

    public function test_si_el_modelo_tiene_otra_categoria_la_del_activo_no_cambia_ni_se_borra_la_ficha(): void
    {
        // Como el All in One con modelo de teclado: el modelo tiene otra categoría.
        $idTeclado = $this->idCategoria('TECLADO', false);
        DB::table('modelo')->where('nombre', 'PRODESK 400')->update(['id_categoria' => $idTeclado]);
        $activo = $this->activoDeSiga();
        $activo->update(['id_categoria' => $this->idCategoria('CPU')]);
        DB::table('activo_tecnico')->updateOrInsert(['id_activo' => $activo->id_activo], ['procesador' => 'Core i5 (OCS)']);

        $this->guardar($activo->refresh())->assertSessionHasNoErrors();

        $this->assertSame($this->idCategoria('CPU'), $activo->refresh()->id_categoria);
        $this->assertSame('Core i5 (OCS)', DB::table('activo_tecnico')->where('id_activo', $activo->id_activo)->value('procesador'));
    }

    public function test_si_la_categoria_no_requiere_ficha_la_ficha_existente_se_conserva(): void
    {
        $activo = $this->activoDeSiga(['marca_nombre' => 'S/M', 'modelo' => null]);
        DB::table('activo_tecnico')->updateOrInsert(['id_activo' => $activo->id_activo], ['procesador' => 'Core i5']);

        // Se reclasifica a una categoría sin ficha (el caso DECO 01).
        $this->guardar($activo, ['id_modelo' => '', 'id_categoria' => $this->idCategoria('Mouse', false)])
            ->assertSessionHasNoErrors();

        $this->assertSame($this->idCategoria('Mouse', false), $activo->refresh()->id_categoria);
        $this->assertSame('Core i5', DB::table('activo_tecnico')->where('id_activo', $activo->id_activo)->value('procesador'));
    }

    public function test_elegir_un_modelo_que_sugiere_otra_categoria_no_cambia_la_del_activo(): void
    {
        $idModeloLaptop = DB::table('modelo')->insertGetId([
            'id_marca' => $this->idMarca('HP'), 'nombre' => 'PROBOOK 440', 'id_categoria' => $this->idCategoria('Laptop'),
        ]);
        $activo = $this->activoDeSiga();

        $this->guardar($activo, ['id_modelo' => $idModeloLaptop])->assertSessionHasNoErrors();

        $activo->refresh();
        $this->assertSame($idModeloLaptop, $activo->id_modelo);
        $this->assertSame($this->idCategoria('CPU'), $activo->id_categoria);
    }

    public function test_el_codigo_patrimonial_de_un_activo_de_siga_no_se_cambia(): void
    {
        $activo = $this->activoDeSiga();
        $original = $activo->codigo_patrimonial;

        $this->get(route('activos.edit', $activo->id_activo))->assertOk()->assertSee('Lo asigna SIGA');

        // Aunque se envíe otro (o uno inválido), se conserva el de SIGA.
        $this->guardar($activo, ['codigo_patrimonial' => '1234-2026'])->assertSessionHasNoErrors();
        $this->assertSame($original, $activo->refresh()->codigo_patrimonial);
    }

    public function test_el_codigo_siga_de_un_activo_vinculado_no_se_cambia(): void
    {
        $activo = $this->activoDeSiga();
        $original = $activo->codigo_siga;

        $this->guardar($activo, ['codigo_siga' => '1372-1-99999'])->assertSessionHasNoErrors();

        $this->assertSame($original, $activo->refresh()->codigo_siga);
    }

    public function test_un_activo_manual_con_codigo_siga_escrito_a_mano_se_puede_corregir(): void
    {
        $manual = Activo::create([
            'codigo_patrimonial' => '999999999998',
            'codigo_siga' => '1372-1-TYPO',
            'numero_serie' => 'MANUAL-2',
            'condicion_actual' => 'BUENO',
            'id_categoria' => $this->idCategoria('CPU'),
            'id_marca' => $this->idMarca('HP'),
            'id_responsable_actual' => $this->idColaborador,
            'id_ubicacion_actual' => $this->idUbicacionA,
            'origen_registro' => 'MANUAL',
        ]);
        $this->assertFalse($manual->vinculadoASiga(), 'Sin snapshot no está vinculado.');

        $this->guardar($manual, ['codigo_siga' => '1372-1-500', 'codigo_patrimonial' => '740800000555'])->assertSessionHasNoErrors();

        $manual->refresh();
        $this->assertSame('1372-1-500', $manual->codigo_siga);
        $this->assertSame('740800000555', $manual->codigo_patrimonial);
    }

    public function test_un_activo_manual_valida_el_formato_sbn_al_editar(): void
    {
        $manual = Activo::create([
            'codigo_patrimonial' => '999999999999',
            'numero_serie' => 'MANUAL-1',
            'condicion_actual' => 'BUENO',
            'id_categoria' => $this->idCategoria('CPU'),
            'id_marca' => $this->idMarca('HP'),
            'id_responsable_actual' => $this->idColaborador,
            'id_ubicacion_actual' => $this->idUbicacionA,
            'origen_registro' => 'MANUAL',
        ]);

        $this->guardar($manual, ['codigo_patrimonial' => '9999-2026'])->assertSessionHasErrors('codigo_patrimonial');
        $this->guardar($manual, ['codigo_patrimonial' => '740800000777'])->assertSessionHasNoErrors();
        $this->assertSame('740800000777', $manual->refresh()->codigo_patrimonial);
    }

    public function test_otros_activos_con_la_misma_serie_ignora_las_no_validas(): void
    {
        $this->activoDeSiga(['nro_serie' => 'S/S']);
        $this->activoDeSiga(['nro_serie' => 'ABC-1']);

        $this->assertCount(0, NumeroSerie::otrosActivosConLaMisma('S/S'));
        $this->assertCount(1, NumeroSerie::otrosActivosConLaMisma('abc 1'));
    }
}
