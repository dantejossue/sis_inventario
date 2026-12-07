<?php

namespace Tests\Feature\Catalogos;

use App\Models\Activo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Fase 2, parte 6: las pantallas muestran la marca del activo aunque no tenga
 * modelo, y el catálogo de modelos respeta las nuevas reglas.
 */
class PantallasConMarcaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private Activo $activo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->actingAs($this->usuarioConRol('ADMINISTRADOR'));

        // Activo de SIGA con marca y sin modelo (antes: modelo de relleno "SIN MODELO").
        $fila = $this->filaEspejo(['marca_nombre' => 'HP', 'modelo' => 'S/M']);
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $this->activo = $this->activoSiga($fila);
    }

    public function test_las_pantallas_muestran_la_marca_sin_modelo(): void
    {
        $this->assertSame('HP', $this->activo->marcaModelo());

        $this->get(route('activos.ver', $this->activo->id_activo))->assertOk()->assertSee('HP');
        $this->get(route('activos.etiquetas', ['ids' => $this->activo->id_activo]))->assertOk()->assertSee('HP');
        $this->get(route('activos.index'))->assertOk();
        $this->get(route('home'))->assertOk();
        $this->get(route('movimientos.index'))->assertOk();
        $this->get(route('mantenimientos.index'))->assertOk();
        $this->get(route('bajas.index'))->assertOk();
        $this->get(route('marcas.index'))->assertOk()->assertSee('Categoría sugerida');
    }

    public function test_el_listado_trae_la_marca_del_activo(): void
    {
        $fila = collect($this->get(route('activos.index'))->viewData('activos'))
            ->firstWhere('id_activo', $this->activo->id_activo);

        $this->assertSame('HP', $fila['marca_nombre']);
        $this->assertSame('—', $fila['modelo_nombre']);
        $this->assertSame('CPU', $fila['categoria_nombre']);
    }

    public function test_el_catalogo_no_repite_un_nombre_de_modelo_en_la_marca_aunque_cambie_la_categoria(): void
    {
        $this->postJson(route('modelos.store'), [
            'id_marca' => $this->idMarca('HP'),
            'id_categoria' => $this->idCategoria('Laptop'),
            'nombre' => 'prodesk 400',
        ])->assertStatus(422)->assertJsonValidationErrors('nombre');
    }

    public function test_no_se_puede_cambiar_la_marca_de_un_modelo_con_activos(): void
    {
        $idProdesk = (int) DB::table('modelo')->where('nombre', 'PRODESK 400')->value('id_modelo');
        $this->activo->update(['id_modelo' => $idProdesk]);

        $this->putJson(route('modelos.update', $idProdesk), [
            'id_marca' => $this->idMarca('LENOVO'),
            'nombre' => 'PRODESK 400',
        ])->assertStatus(422)->assertJsonValidationErrors('id_marca');

        // Sin cambiar de marca, el modelo sí se edita.
        $this->putJson(route('modelos.update', $idProdesk), [
            'id_marca' => $this->idMarca('HP'),
            'id_categoria' => $this->idCategoria('CPU'),
            'nombre' => 'PRODESK 400 PRUEBA',
        ])->assertOk();
    }
}
