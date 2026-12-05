<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Pantalla de pendientes SIGA, tipo UBICACION: el ambiente de SIGA no tiene
 * sede, así que se puede asociar o crear en cualquier sede, y la ubicación
 * queda con el código SIGA del pendiente.
 */
class PendientesUbicacionTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private int $idOtraSede;

    private int $idPendiente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->idOtraSede = $this->crearSede('OTRA SEDE', '7-547');

        // Un bien en un ambiente que GAPTI no conoce todavía.
        $this->cargarEspejo($this->filaEspejo($this->ambiente('125-103', 'LABORATORIO DE REDES')));
        $this->sincronizar();
        $this->idPendiente = DB::table('siga_pendientes')->where('tipo', 'UBICACION')->value('id_pendiente');

        $this->actingAs($this->usuarioConRol('ADMINISTRADOR'));
    }

    public function test_la_pantalla_muestra_el_codigo_siga_como_contexto(): void
    {
        $this->get(route('siga.pendientes.index'))
            ->assertOk()
            ->assertSee('Código SIGA: 125-103')
            ->assertSee('Elige la sede…', false);
    }

    public function test_las_opciones_incluyen_ubicaciones_de_otras_sedes_y_primero_las_del_mismo_codigo(): void
    {
        $idConCodigo = $this->crearUbicacion($this->idOtraSede, 'LAB REDES', ['codigo_siga' => '125-103']);

        $resultados = collect($this->getJson(route('siga.pendientes.opciones', $this->idPendiente))->assertOk()->json('results'));

        $this->assertSame($idConCodigo, $resultados->first()['id']);
        $this->assertStringContainsString('OTRA SEDE', $resultados->first()['text']);
        $this->assertTrue($resultados->contains('id', $this->idUbicacionA), 'También lista las de la sede principal.');
    }

    public function test_asociar_a_una_ubicacion_de_otra_sede_le_asigna_el_codigo_y_la_corrida_la_toma_como_referencia(): void
    {
        $idLab = $this->crearUbicacion($this->idOtraSede, 'LABORATORIO DE REDES');

        $this->postJson(route('siga.pendientes.asociar', $this->idPendiente), ['id_destino' => $idLab])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame('125-103', DB::table('ubicaciones')->where('id_ubicacion', $idLab)->value('codigo_siga'));
        $pendiente = DB::table('siga_pendientes')->where('id_pendiente', $this->idPendiente)->first();
        $this->assertSame('RESUELTO', $pendiente->estado);
        $this->assertSame($idLab, (int) $pendiente->id_destino_resuelto);

        // La corrida la guarda como "según SIGA"; el bien sigue por ubicar (la ubica la OTI).
        $this->sincronizar();
        $this->assertSame($idLab, DB::table('siga_asset_snapshots')->value('id_ubicacion_siga'));
        $this->assertNull(DB::table('activo')->value('id_ubicacion_actual'));
    }

    public function test_asociar_no_pisa_un_codigo_siga_existente(): void
    {
        $this->postJson(route('siga.pendientes.asociar', $this->idPendiente), ['id_destino' => $this->idUbicacionA])
            ->assertOk();

        $this->assertSame('100-1', DB::table('ubicaciones')->where('id_ubicacion', $this->idUbicacionA)->value('codigo_siga'));

        // Igual queda el alias por código: la corrida lo usa como referencia.
        $this->sincronizar();
        $this->assertSame($this->idUbicacionA, DB::table('siga_asset_snapshots')->value('id_ubicacion_siga'));
    }

    public function test_crear_exige_la_sede(): void
    {
        $this->postJson(route('siga.pendientes.crear', $this->idPendiente), ['nombre' => 'LABORATORIO DE REDES', 'tipo' => 'LABORATORIO'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('id_sede');
    }

    public function test_crear_en_otra_sede_asigna_el_codigo_siga(): void
    {
        $respuesta = $this->postJson(route('siga.pendientes.crear', $this->idPendiente), [
            'id_sede' => $this->idOtraSede,
            'nombre' => 'LABORATORIO DE REDES',
            'tipo' => 'LABORATORIO',
        ])->assertOk();

        $ubicacion = DB::table('ubicaciones')->where('id_ubicacion', $respuesta->json('id_destino'))->first();
        $this->assertSame($this->idOtraSede, $ubicacion->id_sede);
        $this->assertSame('125-103', $ubicacion->codigo_siga);
    }

    public function test_un_pendiente_cerrado_solo_se_muestra_como_tal(): void
    {
        // El bien pasa a un ambiente conocido: el pendiente se cierra solo.
        $this->cargarEspejo($this->filaEspejo(['secuencia' => 1] + $this->ambiente('100-1', 'OFICINA A')));
        $this->sincronizar();

        $this->get(route('siga.pendientes.index', ['estado' => 'RESUELTO']))
            ->assertOk()
            ->assertSee('Se cerró solo: ya no aparece en SIGA');
    }
}
