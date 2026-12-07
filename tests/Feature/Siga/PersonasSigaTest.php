<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Un bien con "Estado de uso: NO" en SIGA se ve como "Sin uso" aunque tenga
 * responsable. La ficha no muestra las personas del SIGA: el responsable lo
 * lleva GAPTI (por trámite) y SIGA puede quedar desactualizado.
 */
class PersonasSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    public function test_un_bien_sin_uso_en_siga_se_ve_sin_uso_y_conserva_su_responsable(): void
    {
        $this->crearCatalogosSiga();
        $fila = $this->filaEspejo([
            'estado_actual' => 'N',
            'empleado' => '00099999',
            'empleado_nombre' => 'PEREZ ROJAS ANA',
            'empleado_final_nombre' => 'QUISPE LOPEZ LUIS',
        ]);
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $activo = $this->activoSiga($fila);

        $this->assertSame('DISPONIBLE', $activo->situacion_actual);
        $this->assertNotNull($activo->id_responsable_actual, 'Sin uso no quiere decir sin responsable.');

        $this->actingAs($this->usuarioConRol('ADMINISTRADOR'))
            ->get(route('activos.ver', $activo->id_activo))
            ->assertOk()
            ->assertSee('Sin uso')
            ->assertDontSee('QUISPE LOPEZ LUIS')
            ->assertDontSee('PEREZ ROJAS ANA');
    }
}
