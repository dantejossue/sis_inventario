<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * F4 de catálogos curados: si el SIGA cambia el nombre de una marca o familia
 * ya enlazada por código, el bien sigue igual y queda un aviso en Pendientes.
 */
class CambioNombreSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->actingAs($this->usuarioConRol());
    }

    public function test_una_marca_renombrada_en_el_siga_sigue_enlazada_y_avisa(): void
    {
        $fila = $this->filaEspejo(['marca_nombre' => 'HP INC', 'tipo_marca' => '1', 'marca' => 1122]);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->assertSame($this->idMarca('HP'), $this->activoSiga($fila)->id_marca);
        $pendiente = DB::table('siga_pendientes')->where('tipo', 'MARCA')->sole();
        $this->assertSame(['HP INC', '1-1122', 'PENDIENTE'], [$pendiente->valor_origen, $pendiente->contexto, $pendiente->estado]);

        $this->get(route('siga.pendientes.index'))->assertOk()
            ->assertSee('Cambió de nombre en el SIGA')
            ->assertSee('Antes: HP');

        $this->postJson(route('siga.pendientes.aceptarNombre', $pendiente->id_pendiente))->assertOk();
        $this->assertSame('HP INC', DB::table('siga_marca')->where('codigo_marca', '1-1122')->value('nombre_marca_siga'));
        $this->assertSame($this->idMarca('HP'), (int) DB::table('siga_marca')->where('codigo_marca', '1-1122')->value('id_marca'));
        $this->assertFalse(DB::table('siga_pendientes')->exists());
        $this->assertTrue(DB::table('auditoria_cambios')->where('entidad_tipo', 'SIGA_PENDIENTE')->where('entidad_id', $pendiente->id_pendiente)->exists());

        $this->sincronizar();
        $this->assertFalse(DB::table('siga_pendientes')->exists());
    }

    public function test_una_familia_renombrada_en_el_siga_sigue_en_su_categoria_y_avisa(): void
    {
        $antes = DB::table('siga_familia_categoria')->where('codigo_familia', '74-9493')->first();
        $fila = $this->filaEspejo(['grupo_bien' => '74', 'familia_bien' => '9493', 'familia_nombre' => 'TABLETA ELECTRONICA']);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->assertSame((int) $antes->id_categoria, $this->activoSiga($fila)->id_categoria);
        $pendiente = DB::table('siga_pendientes')->where('tipo', 'CATEGORIA')->sole();
        $this->assertSame(['TABLETA ELECTRONICA', '74-9493'], [$pendiente->valor_origen, $pendiente->contexto]);

        $this->postJson(route('siga.pendientes.aceptarNombre', $pendiente->id_pendiente))->assertOk();
        $this->assertSame('TABLETA ELECTRONICA', DB::table('siga_familia_categoria')->where('codigo_familia', '74-9493')->value('nombre_familia_siga'));
    }

    public function test_solo_cambian_mayusculas_o_espacios_no_avisa(): void
    {
        $this->cargarEspejo($this->filaEspejo(['marca_nombre' => '  hp ', 'tipo_marca' => '1', 'marca' => 1122]));
        $this->sincronizar();

        $this->assertFalse(DB::table('siga_pendientes')->exists());
    }

    public function test_aceptar_nombre_no_aplica_a_un_codigo_nuevo(): void
    {
        $this->cargarEspejo($this->filaEspejo(['marca_nombre' => 'NUEVA MARCA', 'tipo_marca' => '1', 'marca' => 9999, 'modelo' => null]));
        $this->sincronizar();

        $id = DB::table('siga_pendientes')->where('tipo', 'MARCA')->value('id_pendiente');
        $this->postJson(route('siga.pendientes.aceptarNombre', $id))->assertStatus(422);
        $this->get(route('siga.pendientes.index'))->assertOk()->assertDontSee('Antes: ');
    }

    public function test_los_pendientes_de_ubicacion_de_antes_no_se_muestran_ni_se_gestionan(): void
    {
        $id = DB::table('siga_pendientes')->insertGetId(['tipo' => 'UBICACION', 'valor_origen' => 'AMBIENTE VIEJO', 'contexto' => '300-7', 'estado' => 'PENDIENTE'], 'id_pendiente');

        $this->get(route('siga.pendientes.index'))->assertOk()->assertDontSee('AMBIENTE VIEJO');
        $this->postJson(route('siga.pendientes.ignorar', $id))->assertNotFound();
    }
}
