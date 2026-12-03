<?php

namespace Tests\Feature\Siga;

use App\Services\Siga\SigaEspejoValidador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/** Validación de una copia de SIGA antes de reemplazar el espejo (diagnóstico 2026-11-30, §6). */
class SigaEspejoValidadorTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private SigaEspejoValidador $validador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validador = new SigaEspejoValidador();
    }

    /** @return list<array> */
    private function copia(int $filas): array
    {
        return array_map(fn () => $this->filaSigaCompleta(), range(1, $filas));
    }

    public function test_una_copia_correcta_pasa_todas_las_comprobaciones(): void
    {
        $resultado = $this->validador->validar($this->copia(3), 3);

        $this->assertTrue($resultado->valido(), $resultado->resumen());
        // Lo que sirve de SIGA para un equipo TI, con el nombre de cada código (2026-12-03).
        $this->assertCount(75, $this->validador->columnasEsperadas());
        foreach (['sede_nombre', 'centro_costo_nombre', 'empleado_final_nombre', 'empleado_nombre', 'familia_nombre', 'fecha_alta', 'fecha_mod'] as $columna) {
            $this->assertContains($columna, $this->validador->columnasEsperadas());
        }
    }

    /**
     * Lo que produce siga:extraer (alias de la consulta + nombres que pone
     * SigaNombres) es exactamente lo que espera el espejo: si se cambia uno
     * sin el otro, la copia real se rechazaría por columnas faltantes o sobrantes.
     */
    public function test_el_extractor_produce_exactamente_las_columnas_del_espejo(): void
    {
        $consulta = (new \ReflectionClassConstant(\App\Services\Siga\SigaExtractor::class, 'QUERY'))->getValue();
        preg_match_all('/\bAS (\w+)/', $consulta, $alias);
        $producidas = array_merge($alias[1], array_keys(\App\Services\Siga\SigaNombres::CATALOGOS));

        $this->assertSame([], array_diff($this->validador->columnasEsperadas(), $producidas), 'Columnas del espejo que el extractor no llena');
        $this->assertSame([], array_diff($producidas, $this->validador->columnasEsperadas()), 'Columnas del extractor que el espejo no tiene');
        $this->assertSame(count($producidas), count(array_unique($producidas)), 'Columnas repetidas en el extractor');
    }

    public function test_una_copia_vacia_se_rechaza(): void
    {
        $this->assertSame(['vacia'], $this->validador->validar([], 100)->reglasFallidas());
    }

    public function test_filas_sin_todas_las_columnas_o_con_columnas_de_mas_se_rechazan(): void
    {
        $copia = $this->copia(3);
        unset($copia[0]['nro_serie']);
        $copia[1]['columna_extra'] = 'x';

        $resultado = $this->validador->validar($copia, 3);

        $this->assertSame(['columnas_faltantes', 'columnas_sobrantes'], $resultado->reglasFallidas());
        $this->assertStringContainsString('faltan nro_serie', $resultado->resumen());
    }

    public function test_columnas_obligatorias_vacias_se_rechazan(): void
    {
        $copia = $this->copia(2);
        $copia[0]['estado'] = null;
        $copia[1]['codigo_activo'] = '  ';

        $resultado = $this->validador->validar($copia, 2);

        $this->assertSame(['obligatorias_vacias'], $resultado->reglasFallidas());
        $this->assertSame(2, $resultado->errores[0]['cantidad']);
    }

    public function test_un_sbn_que_no_tiene_12_digitos_se_rechaza(): void
    {
        $copia = $this->copia(3);
        $copia[0]['codigo_activo'] = '74089950001';   // 11 dígitos
        $copia[1]['codigo_activo'] = '7408995000AB';  // letras

        $resultado = $this->validador->validar($copia, 3);

        $this->assertSame(['sbn_invalido'], $resultado->reglasFallidas());
        $this->assertSame(2, $resultado->errores[0]['cantidad']);
    }

    public function test_un_codigo_siga_repetido_se_rechaza(): void
    {
        $copia = $this->copia(3);
        $copia[2]['secuencia'] = $copia[0]['secuencia'];

        $resultado = $this->validador->validar($copia, 3);

        $this->assertSame(['codigo_siga_repetido'], $resultado->reglasFallidas());
        $this->assertSame(["1372-1-{$copia[0]['secuencia']}"], $resultado->errores[0]['ejemplos']);
    }

    public function test_el_umbral_rechaza_menos_del_95_por_ciento_y_acepta_el_95(): void
    {
        $this->assertSame(['umbral'], $this->validador->validar($this->copia(94), 100)->reglasFallidas());
        $this->assertTrue($this->validador->validar($this->copia(95), 100)->valido());
        $this->assertTrue($this->validador->validar($this->copia(5), 0)->valido(), 'Sin espejo previo no hay umbral.');
    }

    public function test_forzar_umbral_salta_solo_el_umbral(): void
    {
        $forzado = $this->validador->validar($this->copia(50), 100, forzarUmbral: true);
        $this->assertTrue($forzado->valido());
        $this->assertTrue($forzado->umbralForzado);

        $copia = $this->copia(50);
        $copia[0]['codigo_activo'] = '123';
        $this->assertSame(['sbn_invalido'], $this->validador->validar($copia, 100, forzarUmbral: true)->reglasFallidas());
    }

    public function test_solo_se_muestran_5_ejemplos_por_problema(): void
    {
        $copia = array_map(fn (array $f) => ['codigo_activo' => 'X'] + $f, $this->copia(8));

        $error = $this->validador->validar($copia, 8)->errores[0];

        $this->assertSame(8, $error['cantidad']);
        $this->assertCount(SigaEspejoValidador::EJEMPLOS, $error['ejemplos']);
    }
}
