<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Bienes que desaparecen del SIGA (diagnóstico 2026-11-30, §6): quedan
 * visibles como NO_ENCONTRADO_EN_SIGA, nunca se dan de baja, y la marca se
 * limpia si vuelven.
 */
class BienesDesaparecidosTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
    }

    public function test_un_bien_que_sale_del_espejo_queda_no_encontrado_sin_otros_cambios(): void
    {
        $queda = $this->filaEspejo();
        $sale = $this->filaEspejo();
        $this->cargarEspejo($queda, $sale);
        $this->sincronizar();

        $this->cargarEspejo($queda);
        $resultado = $this->sincronizar();

        $activo = $this->activoSiga($sale);
        $this->assertSame('NO_ENCONTRADO_EN_SIGA', $activo->estado_siga);
        $this->assertSame('EN_USO', $activo->situacion_actual, 'Nunca se da de baja por desaparecer.');
        $this->assertFalse($activo->trashed());
        $this->assertNull($activo->id_ubicacion_actual, 'Sigue "Por ubicar": SIGA no asigna ubicación.');
        $this->assertSame(1, $resultado['activos_no_encontrados']);
        $this->assertSame('REGISTRADO', $this->activoSiga($queda)->estado_siga);

        // Sigue contándose mientras no vuelva.
        $this->assertSame(1, $this->sincronizar()['activos_no_encontrados']);
    }

    public function test_si_el_bien_vuelve_recupera_su_estado(): void
    {
        $queda = $this->filaEspejo();
        $sale = $this->filaEspejo();
        $this->cargarEspejo($queda, $sale);
        $this->sincronizar();
        $this->cargarEspejo($queda);
        $this->sincronizar();

        $this->cargarEspejo($queda, $sale);
        $resultado = $this->sincronizar();

        $this->assertSame('REGISTRADO', $this->activoSiga($sale)->estado_siga);
        $this->assertSame(0, $resultado['activos_no_encontrados']);
    }

    public function test_un_activo_con_baja_logica_no_se_marca(): void
    {
        $queda = $this->filaEspejo();
        $sale = $this->filaEspejo();
        $this->cargarEspejo($queda, $sale);
        $this->sincronizar();
        $this->activoSiga($sale)->delete();

        $this->cargarEspejo($queda);
        $resultado = $this->sincronizar();

        $this->assertSame(0, $resultado['activos_no_encontrados']);
        $this->assertSame('REGISTRADO', $this->activoSiga($sale)->estado_siga);
    }
}
