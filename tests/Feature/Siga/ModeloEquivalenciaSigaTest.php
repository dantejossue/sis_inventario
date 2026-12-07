<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * F3 de catálogos curados: cada texto de modelo del SIGA, dentro de su marca,
 * es una equivalencia de un modelo de GAPTI (siga_modelo).
 */
class ModeloEquivalenciaSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private const MIGRACION = 'database/migrations/2026_12_06_000003_create_siga_modelo_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
    }

    private function idModelo(string $marca, string $nombre): ?int
    {
        $id = DB::table('modelo')->where('id_marca', $this->idMarca($marca))->where('nombre', $nombre)->value('id_modelo');

        return $id === null ? null : (int) $id;
    }

    private function filaPanasonic(string $texto, array $extra = []): array
    {
        return $this->filaEspejo($extra + ['marca_nombre' => 'PANASONIC', 'modelo' => $texto, 'familia_bien' => '8287']);
    }

    public function test_la_migracion_carga_los_modelos_aprobados_y_sus_equivalencias(): void
    {
        $kx = $this->idModelo('PANASONIC', 'KX-T7705');
        $this->assertNotNull($kx);
        $equivalentes = DB::table('siga_modelo')->where('id_modelo', $kx)->pluck('texto_siga')->all();
        foreach (['KX-T7705XB', 'KX-T7705X-B', "kx't7705x'b", 'KX-T770SX-B', 'KX.T7705'] as $texto) {
            $this->assertContains($texto, $equivalentes);
        }

        $this->assertNotNull($this->idModelo('HP', 'PROBOOK 450 G9'));
        $this->assertNull($this->idModelo('HP', 'HP PROBOOK 450 G9'), 'La marca no se repite en el nombre del modelo.');
        $this->assertSame(0, DB::table('siga_modelo')->whereNull('id_modelo')->count());
    }

    public function test_une_los_modelos_que_eran_el_mismo_equipo_y_mueve_sus_activos(): void
    {
        $kx = $this->idModelo('PANASONIC', 'KX-T7705');
        $idMarca = $this->idMarca('PANASONIC');
        $duplicado = DB::table('modelo')->insertGetId(['id_marca' => $idMarca, 'nombre' => 'KX-T7705X-B']);
        $fila = $this->filaPanasonic('OTRO TEXTO');
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $activo = $this->activoSiga($fila);
        DB::table('activo')->where('id_activo', $activo->id_activo)->update(['id_modelo' => $duplicado]);

        $this->artisan('migrate:refresh', ['--path' => self::MIGRACION])->assertSuccessful();

        $this->assertFalse(DB::table('modelo')->where('id_modelo', $duplicado)->exists());
        $this->assertSame($kx, (int) $activo->refresh()->id_modelo);
        $this->assertSame($idMarca, (int) $activo->id_marca);
    }

    public function test_un_texto_del_siga_con_otra_escritura_se_reconoce_sin_pendiente(): void
    {
        $fila = $this->filaPanasonic("kx't7705x'b");
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->assertSame($this->idModelo('PANASONIC', 'KX-T7705'), $this->activoSiga($fila)->id_modelo);
        $this->assertSame(0, DB::table('siga_pendientes')->where('tipo', 'MODELO')->count());
    }

    public function test_un_texto_nuevo_queda_pendiente_y_al_resolverlo_se_guarda_como_equivalencia(): void
    {
        $fila = $this->filaPanasonic('KX T 7705 NEGRO');
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_modelo);
        $pendiente = DB::table('siga_pendientes')->where('tipo', 'MODELO')->sole();

        $kx = $this->idModelo('PANASONIC', 'KX-T7705');
        $this->actingAs($this->usuarioConRol());
        $this->postJson(route('siga.pendientes.asociar', $pendiente->id_pendiente), ['id_destino' => $kx])->assertOk();
        $equivalencia = DB::table('siga_modelo')->where('clave', 'KX T 7705 NEGRO')->sole();
        $this->assertSame([$kx, 'KX T 7705 NEGRO'], [(int) $equivalencia->id_modelo, $equivalencia->texto_siga]);

        $this->sincronizar();
        $this->assertSame($kx, $activo->refresh()->id_modelo);

        $this->postJson(route('siga.pendientes.reabrir', $pendiente->id_pendiente))->assertOk();
        $this->assertNull(DB::table('siga_modelo')->where('clave', 'KX T 7705 NEGRO')->value('id_modelo'));
    }

    public function test_la_tabla_de_modelos_muestra_sus_textos_del_siga(): void
    {
        $this->actingAs($this->usuarioConRol())
            ->get(route('marcas.index'))
            ->assertOk()
            ->assertSee('KX-T7705X-B');
    }
}
