<?php

namespace Tests\Feature\Siga;

use App\Models\Activo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * H1 (conciliación 2026-12-07): si SIGA cambia la categoría, la marca o el
 * modelo de un bien ya registrado y no coincide con GAPTI, se avisa sin tocar
 * el bien. Solo avisa cuando SIGA cambia, no por diferencias que ya existían.
 */
class CambioCatalogoSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private array $fila;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->actingAs($this->usuarioConRol('ADMINISTRADOR'));
    }

    /** Bien HP (código SIGA 1-1122) ya sincronizado. */
    private function bienHp(): Activo
    {
        $this->fila = $this->filaEspejo(['tipo_marca' => '1', 'marca' => 1122, 'marca_nombre' => 'HP', 'modelo' => null]);
        $this->cargarEspejo($this->fila);
        $this->sincronizar();

        return $this->activoSiga($this->fila);
    }

    /** Patrimonio corrige la marca en SIGA: ahora dice LENOVO (1-1196). */
    private function sigaPasaALenovo(): void
    {
        $this->cargarEspejo(['marca' => 1196, 'marca_nombre' => 'LENOVO'] + $this->fila);
        $this->sincronizar();
    }

    private function aviso(Activo $activo): ?string
    {
        return $this->snapshotDe($activo)->aviso_catalogo;
    }

    public function test_si_siga_cambia_la_marca_gapti_no_cambia_y_avisa(): void
    {
        $activo = $this->bienHp();
        $this->assertNull($this->aviso($activo));

        $this->sigaPasaALenovo();

        $activo->refresh();
        $this->assertSame($this->idMarca('HP'), $activo->id_marca, 'GAPTI no cambia la marca solo.');
        $this->assertSame('["id_marca"]', $this->aviso($activo));
        $this->assertSame('REGISTRADO', $activo->estado_siga, 'Es solo un aviso: no cambia el Estado SIGA.');

        $this->get(route('activos.ver', $activo->id_activo))
            ->assertOk()
            ->assertSee('El SIGA cambió un dato de catálogo de este bien')
            ->assertSee('Marca: GAPTI HP · SIGA LENOVO');

        $fila = collect($this->get(route('activos.index'))->viewData('activos'))->firstWhere('id_activo', $activo->id_activo);
        $this->assertTrue($fila['aviso_catalogo_siga']);

        // El aviso sigue en las corridas siguientes.
        $this->sincronizar();
        $this->assertSame('["id_marca"]', $this->aviso($activo));
    }

    public function test_marcar_revisado_quita_el_aviso_y_vuelve_si_siga_cambia_otra_vez(): void
    {
        $activo = $this->bienHp();
        $this->sigaPasaALenovo();

        $this->post(route('activos.siga.catalogoRevisado', $activo->id_activo))->assertSessionHas('success');

        $this->assertNull($this->aviso($activo));
        $this->assertTrue(DB::table('auditoria_cambios')->where('entidad_id', $activo->id_activo)
            ->where('motivo', 'like', '%revisado, se mantiene GAPTI (Marca: GAPTI HP · SIGA LENOVO)%')->exists());

        $this->sincronizar();
        $this->assertNull($this->aviso($activo), 'SIGA sigue diciendo LENOVO: ya se revisó.');

        $this->cargarEspejo(['marca' => 93, 'marca_nombre' => 'DELL'] + $this->fila);
        $this->sincronizar();
        $this->assertSame('["id_marca"]', $this->aviso($activo), 'SIGA cambió otra vez: avisa de nuevo.');
    }

    public function test_si_gapti_toma_lo_del_siga_el_aviso_se_va_solo(): void
    {
        $activo = $this->bienHp();
        $this->sigaPasaALenovo();

        DB::table('activo')->where('id_activo', $activo->id_activo)->update(['id_marca' => $this->idMarca('LENOVO')]);
        $this->sincronizar();

        $this->assertNull($this->aviso($activo));
    }

    public function test_una_diferencia_que_ya_existia_no_avisa(): void
    {
        $activo = $this->bienHp();
        // TI corrigió la marca en GAPTI (p. ej. en la carga inicial); SIGA no cambia.
        DB::table('activo')->where('id_activo', $activo->id_activo)->update(['id_marca' => $this->idMarca('DELL')]);

        $this->sincronizar();
        $this->sincronizar();

        $this->assertNull($this->aviso($activo));
        $this->get(route('activos.ver', $activo->id_activo))->assertOk()->assertDontSee('avisoCatalogoSiga');
    }

    public function test_un_snapshot_sin_linea_base_de_catalogo_no_avisa(): void
    {
        $activo = $this->bienHp();
        // Snapshot de antes de H1: sin categoría, marca ni modelo del SIGA.
        DB::table('siga_asset_snapshots')->where('id_activo', $activo->id_activo)
            ->update(['id_categoria_siga' => null, 'id_marca_siga' => null, 'id_modelo_siga' => null]);

        $this->sigaPasaALenovo();

        $this->assertNull($this->aviso($activo), 'La primera corrida solo fija la línea base.');
        $this->assertSame($this->idMarca('LENOVO'), (int) $this->snapshotDe($activo)->id_marca_siga);
    }

    public function test_marcar_revisado_sin_aviso_no_hace_nada(): void
    {
        $activo = $this->bienHp();

        $this->post(route('activos.siga.catalogoRevisado', $activo->id_activo))->assertSessionHas('error');
    }
}
