<?php

namespace Tests\Feature\Siga;

use App\Models\ActivoTecnico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Categoría Tableta (SIGA 74-08-9493 TABLETA PAD) con ficha técnica
 * (diagnóstico 2026-11-30, §4).
 */
class CategoriaTabletaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        DB::table('modelo')->insert(['id_marca' => $this->idMarca('LENOVO'), 'nombre' => 'TB330XU']);
    }

    private function filaTableta(array $valores = []): array
    {
        return $this->filaEspejo($valores + [
            'familia_bien' => '9493',
            'familia_nombre' => 'TABLETA PAD',
            'nombre_item' => 'TABLETA PAD',
            'marca_nombre' => 'LENOVO',
            'modelo' => 'TB330XU',
        ]);
    }

    private function idTableta(): int
    {
        return (int) DB::table('categoria_activo')->where('nombre', 'Tableta')->value('id_categoria');
    }

    public function test_la_migracion_crea_tableta_con_ficha_tecnica(): void
    {
        $categoria = DB::table('categoria_activo')->where('nombre', 'Tableta')->sole();

        $this->assertSame('COMPUTO', $categoria->perfil_tecnico);
        $this->assertSame('ACTIVO', $categoria->estado);
    }

    public function test_un_bien_nuevo_de_la_familia_9493_se_crea_como_tableta_con_ficha(): void
    {
        $fila = $this->filaTableta();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame($this->idTableta(), $activo->id_categoria);
        $this->assertSame('REGISTRADO', $activo->estado_siga);
        $this->assertTrue(ActivoTecnico::where('id_activo', $activo->id_activo)->exists());
        $this->assertSame(0, DB::table('siga_pendientes')->where('tipo', 'CATEGORIA')->count());
    }

    public function test_un_activo_existente_sin_categoria_la_recibe_con_su_ficha_al_enlazar_su_familia(): void
    {
        // Como estaban los 28: la categoría no existía al crearlos (la familia queda sin categoría).
        DB::table('modelo')->where('id_categoria', $this->idTableta())->update(['id_categoria' => null]);
        DB::table('categoria_activo')->where('nombre', 'Tableta')->delete();
        $this->assertNull(DB::table('siga_familia_categoria')->where('codigo_familia', '74-9493')->value('id_categoria'));
        $fila = $this->filaTableta(['estado_actual' => 'N']); // DISPONIBLE
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_categoria);
        $this->assertSame('OBSERVADO', $activo->estado_siga);
        $this->assertFalse(ActivoTecnico::where('id_activo', $activo->id_activo)->exists());
        $pendiente = DB::table('siga_pendientes')->where('tipo', 'CATEGORIA')->sole();
        $this->assertSame(['PENDIENTE', 'TABLETA PAD', '74-9493'], [$pendiente->estado, $pendiente->valor_origen, $pendiente->contexto]);

        // Se vuelve a crear la categoría y TI enlaza la familia desde Pendientes.
        // (Como la dejó su migración; desde 2026-12-07 la ficha la da el perfil técnico.)
        DB::table('categoria_activo')->insert(['nombre' => 'Tableta', 'icono' => 'bxs-devices', 'perfil_tecnico' => 'COMPUTO', 'estado' => 'ACTIVO']);
        $this->actingAs($this->usuarioConRol())
            ->postJson(route('siga.pendientes.asociar', $pendiente->id_pendiente), ['id_destino' => $this->idTableta()])
            ->assertOk();
        $this->assertSame($this->idTableta(), (int) DB::table('siga_familia_categoria')->where('codigo_familia', '74-9493')->value('id_categoria'));
        $this->sincronizar();

        $activo->refresh();
        $this->assertSame($this->idTableta(), $activo->id_categoria);
        $this->assertSame('REGISTRADO', $activo->estado_siga);
        $this->assertSame('DISPONIBLE', $activo->situacion_actual, 'La situación no cambia.');
        $ficha = ActivoTecnico::where('id_activo', $activo->id_activo)->sole();
        $this->assertSame(ActivoTecnico::estadoOperativoPara('DISPONIBLE'), $ficha->estado_operativo);
        $this->assertSame('RESUELTO', DB::table('siga_pendientes')->where('tipo', 'CATEGORIA')->value('estado'));
    }

    public function test_una_categoria_puesta_a_mano_no_se_pisa(): void
    {
        $fila = $this->filaTableta();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        // Reclasificación manual (el caso DECO 01).
        $activo = $this->activoSiga($fila);
        $idMouse = $this->idCategoria('Mouse', false);
        $activo->update(['id_categoria' => $idMouse]);
        $this->sincronizar();

        $this->assertSame($idMouse, $activo->refresh()->id_categoria);
    }
}
