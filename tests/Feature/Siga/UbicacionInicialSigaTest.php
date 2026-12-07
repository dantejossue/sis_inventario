<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/** Arranque (opción b): siga:ubicacion-inicial ubica los "Por ubicar" donde el SIGA lo indica claramente. */
class UbicacionInicialSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
    }

    public function test_ubica_los_bienes_por_ubicar_con_la_ubicacion_clara_del_siga_y_audita(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_ubicacion_actual, 'La sincronización lo deja "Por ubicar".');

        $this->artisan('siga:ubicacion-inicial', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($activo->refresh()->id_ubicacion_actual, 'En prueba no escribe.');

        $this->artisan('siga:ubicacion-inicial')->expectsOutputToContain('Bienes ubicados: 1.')->assertSuccessful();
        $this->assertSame($this->idUbicacionA, $activo->refresh()->id_ubicacion_actual);
        $this->assertTrue(DB::table('auditoria_cambios')->where('entidad_tipo', 'ACTIVO')
            ->where('entidad_id', $activo->id_activo)->where('motivo', 'like', '%arranque%')->exists());
    }

    public function test_con_el_codigo_repetido_en_varias_sedes_usa_la_sede_que_indica_el_siga(): void
    {
        $idOtraSede = $this->crearSede('OTRA SEDE', '7-547');
        $enOtraSede = $this->crearUbicacion($idOtraSede, 'OFICINA A', ['codigo_siga' => '100-1']);
        $fila = $this->filaEspejo(['sede' => 7, 'pliego' => 547]);
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $this->assertNull($this->snapshotDe($this->activoSiga($fila))->id_ubicacion_siga, 'Código repetido: el sync no lo resuelve.');

        $this->artisan('siga:ubicacion-inicial')->expectsOutputToContain('Bienes ubicados: 1.')->assertSuccessful();
        $this->assertSame($enOtraSede, $this->activoSiga($fila)->id_ubicacion_actual);
    }

    public function test_no_pisa_una_ubicacion_puesta_ni_ubica_si_el_codigo_es_ambiguo_en_la_misma_sede(): void
    {
        $this->crearUbicacion($this->idSedePrincipal, 'OFICINA A BIS', ['codigo_siga' => '100-1']);
        $ambiguo = $this->filaEspejo();
        $ubicado = $this->filaEspejo(['secuencia' => 2, 'codigo_activo' => '740899500002']);
        $this->cargarEspejo($ambiguo, $ubicado);
        $this->sincronizar();
        DB::table('activo')->where('codigo_siga', $this->activoSiga($ubicado)->codigo_siga)->update(['id_ubicacion_actual' => $this->idUbicacionB]);

        $this->artisan('siga:ubicacion-inicial')->expectsOutputToContain('Bienes ubicados: 0.')->assertSuccessful();

        $this->assertNull($this->activoSiga($ambiguo)->id_ubicacion_actual);
        $this->assertSame($this->idUbicacionB, $this->activoSiga($ubicado)->id_ubicacion_actual);
    }
}
