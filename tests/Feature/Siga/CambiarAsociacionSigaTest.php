<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * H2 de la conciliación: «Cambiar asociación» corrige un valor del SIGA
 * asociado por error. El enlace pasa a la fila correcta y, si se pide, los
 * bienes que ya recibieron la anterior por ese valor también se corrigen;
 * los que TI cambió a mano no se tocan.
 */
class CambiarAsociacionSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->actingAs($this->usuarioConRol());
    }

    /** Dos bienes con una marca nueva del SIGA (código 9-999) asociada por error a HP. */
    private function marcaAsociadaPorError(): array
    {
        $filas = [
            $this->filaEspejo(['marca_nombre' => 'LENOVO X', 'tipo_marca' => '9', 'marca' => 999]),
            $this->filaEspejo(['marca_nombre' => 'LENOVO X', 'tipo_marca' => '9', 'marca' => 999]),
        ];
        $this->cargarEspejo(...$filas);
        $this->sincronizar();

        $pendiente = DB::table('siga_pendientes')->where('tipo', 'MARCA')->sole();
        $this->postJson(route('siga.pendientes.asociar', $pendiente->id_pendiente), ['id_destino' => $this->idMarca('HP')])->assertOk();
        $this->sincronizar();

        return [$filas, $pendiente->id_pendiente];
    }

    public function test_cambia_la_marca_y_corrige_los_bienes_que_la_recibieron(): void
    {
        [[$fila1, $fila2], $idPendiente] = $this->marcaAsociadaPorError();
        $hp = $this->idMarca('HP');
        $this->assertSame($hp, $this->activoSiga($fila1)->id_marca);
        $this->assertNotNull($this->activoSiga($fila1)->id_modelo);

        // TI corrigió a mano el segundo bien: ya no lo recibió por este valor.
        $dell = $this->idMarca('DELL');
        $this->activoSiga($fila2)->forceFill(['id_marca' => $dell, 'id_modelo' => null])->save();

        $this->getJson(route('siga.pendientes.afectados', $idPendiente))->assertOk()
            ->assertJson(['destino' => 'HP', 'total' => 1]);

        $lenovo = $this->idMarca('LENOVO');
        $this->postJson(route('siga.pendientes.cambiar', $idPendiente), ['id_destino' => $lenovo, 'aplicar' => 1])
            ->assertOk()->assertJson(['message' => 'Asociación cambiada. Se corrigió 1 bien.']);

        $bien1 = $this->activoSiga($fila1);
        $this->assertSame($lenovo, $bien1->id_marca);
        $this->assertNull($bien1->id_modelo);
        $this->assertSame($dell, $this->activoSiga($fila2)->id_marca);
        $this->assertSame($lenovo, (int) DB::table('siga_marca')->where('codigo_marca', '9-999')->value('id_marca'));
        $this->assertSame($lenovo, (int) DB::table('siga_pendientes')->where('id_pendiente', $idPendiente)->value('id_destino_resuelto'));
        $this->assertTrue(DB::table('auditoria_cambios')->where('entidad_tipo', 'ACTIVO')->where('entidad_id', $bien1->id_activo)->exists());

        // La próxima sincronización ya trae la marca nueva: sin aviso de cambio para el bien corregido.
        $this->sincronizar();
        $this->assertSame($lenovo, $this->activoSiga($fila1)->id_marca);
        $this->assertNull($this->snapshotDe($this->activoSiga($fila1))->aviso_catalogo);
    }

    public function test_sin_corregir_los_bienes_solo_cambia_el_enlace(): void
    {
        [[$fila1], $idPendiente] = $this->marcaAsociadaPorError();
        $lenovo = $this->idMarca('LENOVO');

        $this->postJson(route('siga.pendientes.cambiar', $idPendiente), ['id_destino' => $lenovo, 'aplicar' => 0])
            ->assertOk()->assertJson(['message' => 'Asociación cambiada.']);

        $this->assertSame($this->idMarca('HP'), $this->activoSiga($fila1)->id_marca);
        $this->assertSame($lenovo, (int) DB::table('siga_marca')->where('codigo_marca', '9-999')->value('id_marca'));
    }

    public function test_cambia_la_categoria_de_una_familia(): void
    {
        $fila = $this->filaEspejo(['grupo_bien' => '74', 'familia_bien' => '1234', 'familia_nombre' => 'FAMILIA NUEVA']);
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $pendiente = DB::table('siga_pendientes')->where('tipo', 'CATEGORIA')->sole();

        $cpu = $this->idCategoria('CPU');
        $laptop = $this->idCategoria('LAPTOP');
        $this->postJson(route('siga.pendientes.asociar', $pendiente->id_pendiente), ['id_destino' => $cpu])->assertOk();
        $this->sincronizar();
        $this->assertSame($cpu, $this->activoSiga($fila)->id_categoria);

        $this->postJson(route('siga.pendientes.cambiar', $pendiente->id_pendiente), ['id_destino' => $laptop, 'aplicar' => 1])->assertOk();

        $this->assertSame($laptop, $this->activoSiga($fila)->id_categoria);
        $this->assertSame($laptop, (int) DB::table('siga_familia_categoria')->where('codigo_familia', '74-1234')->value('id_categoria'));
    }

    public function test_solo_se_cambia_un_valor_asociado_y_a_otra_fila(): void
    {
        [, $idPendiente] = $this->marcaAsociadaPorError();

        $this->postJson(route('siga.pendientes.cambiar', $idPendiente), ['id_destino' => $this->idMarca('HP')])
            ->assertStatus(422)->assertJsonValidationErrors('id_destino');

        $this->cargarEspejo($this->filaEspejo(['marca_nombre' => 'OTRA', 'tipo_marca' => '9', 'marca' => 998]));
        $this->sincronizar();
        $abierto = DB::table('siga_pendientes')->where('contexto', '9-998')->sole();
        $this->postJson(route('siga.pendientes.cambiar', $abierto->id_pendiente), ['id_destino' => $this->idMarca('HP')])->assertStatus(422);

        $this->get(route('siga.pendientes.index', ['estado' => 'RESUELTO']))->assertOk()->assertSee('Cambiar asociación');
    }
}
