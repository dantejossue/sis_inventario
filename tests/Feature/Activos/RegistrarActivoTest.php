<?php

namespace Tests\Feature\Activos;

use App\Models\Activo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Registro manual de un activo con el formulario en cascada (fase 2):
 * categoría y marca obligatorias, modelo opcional y de esa marca.
 */
class RegistrarActivoTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->actingAs($this->usuarioConRol('OPERADOR'));
    }

    private function registrar(array $cambios = [])
    {
        return $this->post(route('activos.store'), $cambios + [
            'id_categoria' => $this->idCategoria('CPU'),
            'id_marca' => $this->idMarca('HP'),
            'id_modelo' => '',
            'condicion_actual' => 'NUEVO',
            'codigo_patrimonial' => '740899500001',
            'numero_serie' => 'MXL1234',
            'id_responsable_actual' => $this->idColaborador,
            'id_ubicacion_actual' => $this->idUbicacionA,
        ]);
    }

    public function test_se_registra_con_categoria_y_marca_sin_modelo(): void
    {
        $respuesta = $this->registrar()->assertSessionHasNoErrors();

        $activo = Activo::where('codigo_patrimonial', '740899500001')->sole();
        // CPU tiene perfil técnico: el siguiente paso es completar su ficha.
        $respuesta->assertRedirect(route('activos.ver', $activo->id_activo) . '#tab-tecnico');
        $this->assertSame($this->idCategoria('CPU'), $activo->id_categoria);
        $this->assertSame($this->idMarca('HP'), $activo->id_marca);
        $this->assertNull($activo->id_modelo);
        // CPU lleva ficha técnica: se crea aunque no haya modelo.
        $this->assertTrue(DB::table('activo_tecnico')->where('id_activo', $activo->id_activo)->exists());
    }

    public function test_la_categoria_la_decide_el_activo_y_no_el_modelo(): void
    {
        $idModelo = DB::table('modelo')->insertGetId([
            'id_marca' => $this->idMarca('HP'), 'nombre' => 'PROBOOK 440', 'id_categoria' => $this->idCategoria('Laptop'),
        ]);

        $this->registrar(['id_modelo' => $idModelo])->assertSessionHasNoErrors();

        $activo = Activo::where('codigo_patrimonial', '740899500001')->sole();
        $this->assertSame($idModelo, $activo->id_modelo);
        $this->assertSame($this->idCategoria('CPU'), $activo->id_categoria);
    }

    public function test_categoria_y_marca_son_obligatorias(): void
    {
        $this->registrar(['id_categoria' => '', 'id_marca' => ''])
            ->assertSessionHasErrors(['id_categoria', 'id_marca']);

        $this->assertSame(0, Activo::count());
    }

    public function test_un_modelo_de_otra_marca_se_rechaza(): void
    {
        $idThinkcentre = DB::table('modelo')->insertGetId(['id_marca' => $this->idMarca('LENOVO'), 'nombre' => 'THINKCENTRE M70']);

        $this->registrar(['id_modelo' => $idThinkcentre])->assertSessionHasErrors('id_modelo');
    }

    public function test_el_codigo_patrimonial_debe_ser_un_sbn_de_12_digitos(): void
    {
        foreach (['1234-2026', '74080000123', '7408000012345', '74080000123A'] as $invalido) {
            $this->registrar(['codigo_patrimonial' => $invalido])->assertSessionHasErrors('codigo_patrimonial');
        }

        $this->assertSame(0, Activo::count());
    }

    public function test_un_codigo_siga_que_ya_tiene_otro_activo_se_rechaza(): void
    {
        $this->registrar(['codigo_siga' => '1372-1-500'])->assertSessionHasNoErrors();

        $this->registrar(['codigo_patrimonial' => '740899500002', 'numero_serie' => 'OTRA', 'codigo_siga' => '1372-1-500'])
            ->assertSessionHasErrors('codigo_siga');
    }

    public function test_el_formulario_ofrece_marcas_y_modelos_con_su_marca(): void
    {
        $this->get(route('activos.create'))
            ->assertOk()
            ->assertSee('id="id_marca"', false)
            ->assertSee('PRODESK 400');
    }
}
