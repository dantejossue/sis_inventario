<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * H6 de la conciliación: una categoría, marca o modelo desactivado en
 * Catálogos no se asigna a los bienes que llegan del SIGA (igual que en el
 * formulario de activos). El código queda pendiente hasta asociarlo a otra
 * fila o reactivar esa; los bienes que ya la tienen no cambian.
 */
class DestinoInactivoSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->actingAs($this->usuarioConRol());
    }

    private function desactivar(string $tabla, string $pk, int $id): void
    {
        DB::table($tabla)->where($pk, $id)->update(['estado' => 'INACTIVO']);
    }

    public function test_una_marca_desactivada_no_se_asigna_y_queda_pendiente_hasta_asociarla_a_otra(): void
    {
        $hp = $this->idMarca('HP');
        $this->desactivar('marca', 'id_marca', $hp);

        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_marca);
        $this->assertNull($activo->id_modelo);
        $pendiente = DB::table('siga_pendientes')->where('tipo', 'MARCA')->sole();
        $this->assertSame(['HP', 'PENDIENTE'], [$pendiente->valor_origen, $pendiente->estado]);

        $this->get(route('siga.pendientes.index'))->assertOk()
            ->assertSee('Su destino está desactivado')
            ->assertSee('«HP» se desactivó en Catálogos', false);

        // La lista para asociar no ofrece la marca desactivada ni deja usarla.
        $nueva = $this->idMarca('HP NUEVA');
        $ids = collect($this->getJson(route('siga.pendientes.opciones', [$pendiente->id_pendiente, 'q' => 'HP']))->json('results'))->pluck('id');
        $this->assertContains($nueva, $ids);
        $this->assertNotContains($hp, $ids);
        $this->postJson(route('siga.pendientes.asociar', $pendiente->id_pendiente), ['id_destino' => $hp])->assertStatus(422);

        $this->postJson(route('siga.pendientes.asociar', $pendiente->id_pendiente), ['id_destino' => $nueva])->assertOk();
        $this->sincronizar();

        $this->assertSame($nueva, $this->activoSiga($fila)->id_marca);
        $this->assertSame('RESUELTO', DB::table('siga_pendientes')->where('id_pendiente', $pendiente->id_pendiente)->value('estado'));
    }

    public function test_un_bien_que_ya_tiene_la_marca_no_cambia_al_desactivarla(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $hp = $this->idMarca('HP');

        $this->desactivar('marca', 'id_marca', $hp);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame($hp, $activo->id_marca);
        $this->assertNotNull($activo->id_modelo);
        $this->assertNull($this->snapshotDe($activo)->aviso_catalogo);
        $this->assertSame('PENDIENTE', DB::table('siga_pendientes')->where('tipo', 'MARCA')->value('estado'));
    }

    public function test_una_categoria_desactivada_queda_pendiente_y_al_reactivarla_se_completa(): void
    {
        $idCategoria = (int) DB::table('siga_familia_categoria')->where('codigo_familia', '74-9950')->value('id_categoria');
        $this->desactivar('categoria_activo', 'id_categoria', $idCategoria);

        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->assertNull($this->activoSiga($fila)->id_categoria);
        $this->assertSame('74-9950', DB::table('siga_pendientes')->where('tipo', 'CATEGORIA')->sole()->contexto);

        DB::table('categoria_activo')->where('id_categoria', $idCategoria)->update(['estado' => 'ACTIVO']);
        $this->sincronizar();

        $this->assertSame($idCategoria, $this->activoSiga($fila)->id_categoria);
        $this->assertSame('RESUELTO', DB::table('siga_pendientes')->where('tipo', 'CATEGORIA')->value('estado'));
    }

    public function test_un_modelo_desactivado_no_se_asigna_y_queda_pendiente(): void
    {
        $idModelo = (int) DB::table('modelo')->where('nombre', 'PRODESK 400')->value('id_modelo');
        $this->desactivar('modelo', 'id_modelo', $idModelo);

        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame($this->idMarca('HP'), $activo->id_marca);
        $this->assertNull($activo->id_modelo);
        $this->assertSame('PRODESK 400', DB::table('siga_pendientes')->where('tipo', 'MODELO')->sole()->valor_origen);

        $this->get(route('siga.pendientes.index'))->assertOk()->assertSee('«PRODESK 400» se desactivó en Catálogos', false);
    }
}
