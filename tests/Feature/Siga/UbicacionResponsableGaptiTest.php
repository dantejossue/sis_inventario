<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Ubicación y responsable los lleva GAPTI (decisión 2026-12-05): un bien
 * nuevo entra con el responsable de SIGA (por DNI) y "Por ubicar"; después
 * del alta SIGA no los vuelve a cambiar y lo que diga queda de referencia.
 */
class UbicacionResponsableGaptiTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
    }

    public function test_un_bien_nuevo_entra_con_responsable_y_por_ubicar(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame($this->idColaborador, $activo->id_responsable_actual);
        $this->assertNull($activo->id_ubicacion_actual);
        $this->assertSame($this->idUbicacionA, $this->snapshotDe($activo)->id_ubicacion_siga, 'Lo que dice SIGA queda de referencia.');
        $this->assertSame('REGISTRADO', $activo->estado_siga, 'Estar por ubicar no deja el activo con datos incompletos.');
    }

    public function test_despues_del_alta_siga_no_cambia_ubicacion_ni_responsable(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        // La OTI lo entrega en OFICINA A a otra persona.
        $activo = $this->activoSiga($fila);
        $otroColaborador = $this->crearColaborador('00099999');
        $activo->update(['id_ubicacion_actual' => $this->idUbicacionA, 'id_responsable_actual' => $otroColaborador]);

        // SIGA lo mueve a OFICINA B y a otro usuario final.
        $tercero = $this->crearColaborador('00077777');
        $this->cargarEspejo($this->ambiente('100-2', 'OFICINA B') + ['empleado_final' => '00077777'] + $fila);
        $resultado = $this->sincronizar();

        $activo->refresh();
        $this->assertSame($this->idUbicacionA, $activo->id_ubicacion_actual);
        $this->assertSame($otroColaborador, $activo->id_responsable_actual);
        $this->assertNotSame('PENDIENTE_ACTUALIZACION', $activo->estado_siga, 'No es un conflicto.');
        $this->assertSame(0, $resultado['activos_marcados_pendiente']);

        $snapshot = $this->snapshotDe($activo);
        $this->assertSame($this->idUbicacionB, $snapshot->id_ubicacion_siga);
        $this->assertSame($tercero, $snapshot->id_responsable_siga);
    }

    public function test_un_dni_sin_colaborador_se_completa_cuando_se_resuelve(): void
    {
        $fila = $this->filaEspejo(['empleado_final' => '00055555']);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_responsable_actual);
        $this->assertTrue(DB::table('siga_pendientes')->where('tipo', 'COLABORADOR')->where('valor_origen', '00055555')->exists());

        // Se registra al colaborador en GAPTI: la siguiente corrida lo asigna.
        $idNuevo = $this->crearColaborador('00055555');
        $this->sincronizar();

        $this->assertSame($idNuevo, $activo->refresh()->id_responsable_actual);
        $this->assertNull($activo->id_ubicacion_actual, 'La ubicación sigue por ubicar.');
    }

    public function test_un_responsable_que_gapti_quito_no_se_vuelve_a_llenar(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        // GAPTI lo devuelve a almacén (sin responsable).
        $activo = $this->activoSiga($fila);
        $activo->update(['id_responsable_actual' => null]);
        $this->sincronizar();

        $this->assertNull($activo->refresh()->id_responsable_actual);
    }
}
