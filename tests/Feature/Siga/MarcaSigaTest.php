<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Fase 2: siga:sync concilia la marca como dato propio del activo, ya no usa
 * el modelo de relleno "SIN MODELO" y REGISTRADO = categoría + marca.
 */
class MarcaSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
    }

    private function idModelo(string $nombre): int
    {
        return (int) DB::table('modelo')->where('nombre', $nombre)->value('id_modelo');
    }

    public function test_con_modelo_sm_queda_con_marca_sin_modelo_y_registrado(): void
    {
        $fila = $this->filaEspejo(['modelo' => 'S/M']);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame($this->idMarca('HP'), $activo->id_marca);
        $this->assertNull($activo->id_modelo);
        $this->assertSame('REGISTRADO', $activo->estado_siga);
        $this->assertFalse(DB::table('modelo')->where('nombre', 'SIN MODELO')->exists());
        $this->assertSame(0, DB::table('siga_pendientes')->count());
    }

    public function test_un_modelo_desconocido_queda_pendiente_pero_el_activo_esta_registrado(): void
    {
        $fila = $this->filaEspejo(['modelo' => 'ELITEDESK 800']);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame($this->idMarca('HP'), $activo->id_marca);
        $this->assertNull($activo->id_modelo);
        $this->assertSame('REGISTRADO', $activo->estado_siga);

        $pendiente = DB::table('siga_pendientes')->where('tipo', 'MODELO')->sole();
        $this->assertSame('ELITEDESK 800', $pendiente->valor_origen);
        $this->assertSame((string) $this->idMarca('HP'), $pendiente->contexto);
    }

    public function test_cuando_el_modelo_pendiente_se_crea_la_siguiente_corrida_lo_asigna(): void
    {
        $fila = $this->filaEspejo(['modelo' => 'ELITEDESK 800']);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        DB::table('modelo')->insert(['id_marca' => $this->idMarca('HP'), 'nombre' => 'ELITEDESK 800']);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame($this->idModelo('ELITEDESK 800'), $activo->id_modelo);
        $this->assertSame('RESUELTO', DB::table('siga_pendientes')->where('tipo', 'MODELO')->value('estado'));
    }

    public function test_sin_marca_en_siga_queda_observado(): void
    {
        $fila = $this->filaEspejo(['marca_nombre' => 'SIN MARCA', 'modelo' => 'S/M']);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_marca);
        $this->assertNull($activo->id_modelo);
        $this->assertSame('OBSERVADO', $activo->estado_siga);
    }

    public function test_si_siga_trae_la_marca_despues_se_completa_y_pasa_a_registrado(): void
    {
        $fila = $this->filaEspejo(['marca_nombre' => 'S/M', 'modelo' => 'S/M']);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->cargarEspejo($this->filaEspejo(['secuencia' => $fila['secuencia'], 'marca_nombre' => 'HP', 'modelo' => 'PRODESK 400']));
        $resumen = $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame($this->idMarca('HP'), $activo->id_marca);
        $this->assertSame($this->idModelo('PRODESK 400'), $activo->id_modelo);
        $this->assertSame('REGISTRADO', $activo->estado_siga);
        $this->assertSame(0, $resumen['activos_marcados_pendiente']);
    }

    public function test_una_marca_puesta_a_mano_no_se_pisa_ni_recibe_un_modelo_de_otra_marca(): void
    {
        $fila = $this->filaEspejo(['marca_nombre' => 'S/M', 'modelo' => 'S/M']);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $activo->update(['id_marca' => $this->idMarca('LENOVO')]);

        // Ahora SIGA dice HP PRODESK 400: GAPTI conserva LENOVO y no toma un modelo HP.
        $this->cargarEspejo($this->filaEspejo(['secuencia' => $fila['secuencia'], 'marca_nombre' => 'HP', 'modelo' => 'PRODESK 400']));
        $this->sincronizar();

        $activo->refresh();
        $this->assertSame($this->idMarca('LENOVO'), $activo->id_marca);
        $this->assertNull($activo->id_modelo);
        $this->assertSame('REGISTRADO', $activo->estado_siga);
    }

    public function test_con_la_marca_gcs_su_bien_queda_registrado_con_su_modelo(): void
    {
        $this->assertTrue(DB::table('marca')->where('nombre', 'GCS')->exists(), 'La migración crea la marca GCS.');
        $idModelo = DB::table('modelo')->where('id_marca', $this->idMarca('GCS'))->where('nombre', 'PC27I712D1')->value('id_modelo');
        $this->assertNotNull($idModelo, 'La F3 carga el modelo aprobado.');

        $fila = $this->filaEspejo(['familia_bien' => '7868', 'marca_nombre' => 'GCS', 'modelo' => 'PC27I712D1']);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame($this->idMarca('GCS'), $activo->id_marca);
        $this->assertSame((int) $idModelo, $activo->id_modelo);
        $this->assertSame('REGISTRADO', $activo->estado_siga);
        $this->assertFalse(DB::table('siga_pendientes')->whereIn('tipo', ['MARCA', 'MODELO'])->exists());
    }

    public function test_un_modelo_puesto_a_mano_no_se_pisa(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $idOtro = DB::table('modelo')->insertGetId(['id_marca' => $this->idMarca('HP'), 'nombre' => 'PRODESK 600']);
        $activo = $this->activoSiga($fila);
        $activo->update(['id_modelo' => $idOtro]);

        $this->sincronizar();

        $this->assertSame($idOtro, $activo->refresh()->id_modelo);
    }
}
