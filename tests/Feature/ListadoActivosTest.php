<?php

namespace Tests\Feature;

use App\Http\Controllers\ActivoController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Listado de activos: los dados de baja no cuentan en "Total activos" y se
 * ocultan por defecto (diagnóstico 2026-11-30, §2, alternativa A). El filtro
 * en sí corre en el navegador (activos-table.js).
 */
class ListadoActivosTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    public function test_los_kpi_no_cuentan_las_bajas_en_el_total(): void
    {
        $kpis = ActivoController::kpisListado([
            ['situacion_actual' => 'EN_USO'],
            ['situacion_actual' => 'EN_USO'],
            ['situacion_actual' => 'DISPONIBLE'],
            ['situacion_actual' => 'OBSERVADO'],
            ['situacion_actual' => 'DADO_DE_BAJA'],
            ['situacion_actual' => 'DADO_DE_BAJA'],
        ]);

        $this->assertSame(4, $kpis['total']);
        $this->assertSame(2, $kpis['en_uso']);
        $this->assertSame(1, $kpis['disponible']);
        $this->assertSame(1, $kpis['observado']);
        $this->assertSame(2, $kpis['baja']);
    }

    public function test_la_pagina_muestra_el_total_sin_bajas_y_los_filtros_nuevos(): void
    {
        $this->crearCatalogosSiga();
        $this->cargarEspejo(
            $this->filaEspejo(),
            $this->filaEspejo(),
            $this->filaEspejo(['estado' => '2']), // llega de baja
        );
        $this->sincronizar();

        $this->actingAs($this->usuarioConRol('OPERADOR'))
            ->get(route('activos.index'))
            ->assertOk()
            ->assertViewHas('kpis', fn (array $k) => $k['total'] === 2 && $k['baja'] === 1)
            ->assertSee('<option value="">Vigentes (sin bajas)</option>', false)
            ->assertSee('<option value="TODAS">Todas (con bajas)</option>', false)
            ->assertDontSee('id="filtro-ver-bajas"', false)
            ->assertSee('id="filtro-estado-siga"', false)
            ->assertSee('Dado de baja en SIGA: registrar la baja');
    }
}
