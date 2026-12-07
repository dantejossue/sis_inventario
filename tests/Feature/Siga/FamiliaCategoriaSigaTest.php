<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * F1 de catálogos curados: la categoría de un bien del SIGA sale del código de
 * su familia (siga_familia_categoria), no de su nombre.
 */
class FamiliaCategoriaSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
    }

    public function test_la_migracion_carga_las_32_categorias_y_las_87_familias_aprobadas(): void
    {
        $this->assertSame(87, DB::table('siga_familia_categoria')->count());
        $this->assertSame(0, DB::table('siga_familia_categoria')->whereNull('id_categoria')->count());
        $this->assertSame(32, DB::table('siga_familia_categoria')->distinct()->count('id_categoria'));
        $this->assertSame(
            'All in One',
            DB::table('siga_familia_categoria as f')->join('categoria_activo as c', 'c.id_categoria', '=', 'f.id_categoria')
                ->where('f.codigo_familia', '74-7868')->value('c.nombre'),
        );
        $this->assertSame(0, DB::table('categoria_activo')
            ->whereIn('nombre', ['ACCESS POINT', 'ESTABILIZADOR', 'PROYECTOR', 'ROUTER', 'SWITCH', 'UPS'])->count());
        $this->assertSame(1, DB::table('categoria_activo')->where('nombre', 'Laptop')->count(), 'LAPTOP pasa a Laptop.');
    }

    public function test_renombrar_la_categoria_en_gapti_no_rompe_el_enlace(): void
    {
        $idCpu = $this->idCategoria('CPU');
        DB::table('categoria_activo')->where('id_categoria', $idCpu)->update(['nombre' => 'COMPUTADORA DE ESCRITORIO']);

        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->assertSame($idCpu, $this->activoSiga($fila)->id_categoria);
        $this->assertSame(0, DB::table('siga_pendientes')->where('tipo', 'CATEGORIA')->count());
    }

    public function test_una_familia_nueva_queda_pendiente_y_al_resolverla_se_enlaza(): void
    {
        $fila = $this->filaEspejo(['familia_bien' => '1234', 'familia_nombre' => 'DRON']);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_categoria);
        $pendiente = DB::table('siga_pendientes')->where('tipo', 'CATEGORIA')->sole();
        $this->assertSame(['DRON', '74-1234'], [$pendiente->valor_origen, $pendiente->contexto]);

        $idCamara = $this->idCategoria('Camara web', false);
        $this->actingAs($this->usuarioConRol())
            ->postJson(route('siga.pendientes.asociar', $pendiente->id_pendiente), ['id_destino' => $idCamara])
            ->assertOk();

        $familia = DB::table('siga_familia_categoria')->where('codigo_familia', '74-1234')->sole();
        $this->assertSame([$idCamara, 'DRON', '74', '1234'],
            [(int) $familia->id_categoria, $familia->nombre_familia_siga, $familia->grupo_bien, $familia->familia_bien]);

        $this->sincronizar();
        $this->assertSame($idCamara, $activo->refresh()->id_categoria);

        // Aunque el SIGA le cambie el nombre a la familia, el código la sigue enlazando;
        // solo queda el aviso "cambió de nombre" (F4).
        $this->cargarEspejo(array_merge($fila, ['familia_nombre' => 'VEHICULO AEREO NO TRIPULADO']));
        $this->sincronizar();
        $this->assertSame($idCamara, $activo->refresh()->id_categoria);
        $this->assertSame(['VEHICULO AEREO NO TRIPULADO'], DB::table('siga_pendientes')->where('tipo', 'CATEGORIA')
            ->where('estado', 'PENDIENTE')->pluck('valor_origen')->all());
    }

    public function test_reabrir_el_pendiente_quita_la_categoria_de_la_familia(): void
    {
        $fila = $this->filaEspejo(['familia_bien' => '1234', 'familia_nombre' => 'DRON']);
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $idPendiente = DB::table('siga_pendientes')->where('tipo', 'CATEGORIA')->value('id_pendiente');
        $this->actingAs($this->usuarioConRol());
        $this->postJson(route('siga.pendientes.asociar', $idPendiente), ['id_destino' => $this->idCategoria('CPU')])->assertOk();

        $this->postJson(route('siga.pendientes.reabrir', $idPendiente))->assertOk();

        $this->assertNull(DB::table('siga_familia_categoria')->where('codigo_familia', '74-1234')->value('id_categoria'));
    }

    public function test_la_pantalla_de_categorias_muestra_sus_familias_del_siga(): void
    {
        $this->actingAs($this->usuarioConRol())
            ->get(route('categorias.index'))
            ->assertOk()
            ->assertSee('74-9950')
            ->assertSee('UNIDAD CENTRAL DE PROCESO - CPU');
    }
}
