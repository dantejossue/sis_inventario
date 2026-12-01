<?php

namespace Tests\Feature\Siga;

use App\Models\ActivoTecnico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Bajas que llegan de SIGA (diagnóstico 2026-11-30, §2, alternativa A): una
 * baja de SIGA no se aplica sola a un activo vigente y las bajas no cuentan
 * como OBSERVADO.
 */
class BajasSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
    }

    /** Estado '2' = dado de baja en SIGA; estado_conserv_baja = 3 (malo). */
    private function deBaja(array $fila): array
    {
        return ['estado' => '2', 'nro_mov_baja' => 99, 'estado_conserv_baja' => '3'] + $fila;
    }

    public function test_una_baja_de_siga_no_cambia_la_situacion_y_marca_baja_en_siga(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $activo = $this->activoSiga($fila);
        $this->assertSame('EN_USO', $activo->situacion_actual);

        $this->cargarEspejo($this->deBaja($fila));
        $resultado = $this->sincronizar();

        $activo->refresh();
        $this->assertSame('EN_USO', $activo->situacion_actual, 'La baja no se aplica sola.');
        $this->assertSame('BAJA_EN_SIGA', $activo->estado_siga);
        $this->assertSame('OPERATIVO', ActivoTecnico::where('id_activo', $activo->id_activo)->value('estado_operativo'));
        $this->assertSame(1, $resultado['activos_baja_en_siga']);
        $this->assertSame(0, $resultado['activos_marcados_pendiente'], 'No cuenta como conflicto.');
        $this->assertSame('MALO', $activo->condicion_actual, 'La condición se sigue conciliando.');

        // La marca se mantiene en la corrida siguiente, aunque el snapshot ya tenga la baja.
        $this->assertSame(1, $this->sincronizar()['activos_baja_en_siga']);
        $this->assertSame('BAJA_EN_SIGA', $activo->refresh()->estado_siga);
    }

    public function test_cuando_gapti_registra_la_baja_vuelve_a_registrado(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $this->cargarEspejo($this->deBaja($fila));
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $activo->update(['situacion_actual' => 'DADO_DE_BAJA']);
        $resultado = $this->sincronizar();

        $this->assertSame('REGISTRADO', $activo->refresh()->estado_siga);
        $this->assertSame(0, $resultado['activos_baja_en_siga']);
    }

    public function test_un_bien_que_llega_de_baja_se_crea_dado_de_baja_y_registrado_aunque_no_tenga_modelo(): void
    {
        $fila = $this->deBaja($this->filaEspejo(['modelo' => null])); // HP + modelo genérico
        $this->cargarEspejo($fila);
        $resultado = $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame('DADO_DE_BAJA', $activo->situacion_actual);
        $this->assertSame('REGISTRADO', $activo->estado_siga);
        $this->assertSame(0, $resultado['activos_baja_en_siga']);
    }

    public function test_una_baja_existente_en_observado_pasa_a_registrado(): void
    {
        $fila = $this->deBaja($this->filaEspejo(['modelo' => null]));
        $this->cargarEspejo($fila);
        $this->sincronizar();

        // Como los 92 de hoy: creados de baja cuando las bajas aún contaban como OBSERVADO.
        $activo = $this->activoSiga($fila);
        $activo->update(['estado_siga' => 'OBSERVADO']);
        $this->sincronizar();

        $this->assertSame('REGISTRADO', $activo->refresh()->estado_siga);
    }

    public function test_un_vigente_sin_marca_sigue_en_observado(): void
    {
        // Fase 2: el modelo es opcional; lo que deja OBSERVADO es la falta de marca.
        $fila = $this->filaEspejo(['marca_nombre' => 'S/M', 'modelo' => null]);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->assertSame('OBSERVADO', $this->activoSiga($fila)->estado_siga);
    }

    public function test_ejecutar_la_baja_en_bajas_de_equipos_limpia_baja_en_siga(): void
    {
        Storage::fake('local');
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $this->cargarEspejo($this->deBaja($fila));
        $this->sincronizar();
        $activo = $this->activoSiga($fila);
        $this->assertSame('BAJA_EN_SIGA', $activo->estado_siga);

        $this->actingAs($this->usuarioConRol('OPERADOR'));
        $this->postJson(route('bajas.store'), [
            'id_activo' => $activo->id_activo,
            'causal_baja' => 'OBSOLESCENCIA',
            'motivo' => 'Dado de baja en SIGA',
            'fecha_registro' => now()->toDateString(),
        ])->assertSuccessful();

        $idBaja = DB::table('bajas_activo')->where('id_activo', $activo->id_activo)->value('id_baja');
        $this->put(route('bajas.ejecutar', $idBaja), [
            'fecha_ejecucion' => now()->toDateString(),
            'tipo_documento' => 'ACTA_BAJA',
            'documento' => UploadedFile::fake()->create('acta.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertSuccessful();

        $activo->refresh();
        $this->assertSame('DADO_DE_BAJA', $activo->situacion_actual);
        $this->assertSame('REGISTRADO', $activo->estado_siga);
    }
}
