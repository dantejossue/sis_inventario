<?php

namespace Tests\Unit;

use App\Services\Siga\SigaNombres;
use PHPUnit\Framework\TestCase;

/**
 * SigaNombres pone al lado de cada código de SIGA el nombre de su catálogo,
 * cruzando por la llave primaria en PHP (no en la consulta de bienes).
 */
class SigaNombresTest extends TestCase
{
    /** Catálogos falsos: tabla de SIGA => filas (llave..., nombre). */
    private const CATALOGOS = [
        'SIG_SEDES' => [['sede' => 6, 'pliego' => '547', 'nombre' => 'SEDE FUNDO DON LUIS']],
        'SIG_CENTRO_COSTO' => [['ANO_EJE' => 2026, 'SEC_EJEC' => 1372, 'CENTRO_COSTO' => '01.07.10', 'nombre' => 'ESCUELA PROFESIONAL DE ADMINISTRACION ']],
        'SIG_PERSONAL' => [
            ['sec_ejec' => 1372, 'empleado' => '20738614', 'nombre' => 'PEREZ PEREZ JUAN'],
            ['sec_ejec' => 1372, 'empleado' => '01334485', 'nombre' => 'GOMEZ GOMEZ ANA'],
        ],
        'SIG_UBICAC_FISICA' => [['TIPO_UBICAC' => 105, 'COD_UBICAC' => '103', 'nombre' => 'SEDE CNI - PISO 01 - SL021 - AMBIENTE PARA DOCENTES']],
        'FAMILIA_BIEN_SERV' => [['tipo_bien' => 'B', 'grupo_bien' => '74', 'clase_bien' => '08', 'familia_bien' => '0500', 'nombre' => 'COMPUTADORA PORTATIL']],
        'MP_ESTADO' => [['ESTADO_CONSERV' => '5', 'nombre' => 'Nuevo'], ['ESTADO_CONSERV' => '7', 'nombre' => 'RAEE']],
        'SIG_TIPO_MOVIMIENTO' => [['TIPO_MOVIMTO' => 'I', 'TIPO_TRANSAC' => '1', 'nombre' => 'INGRESO POR COMPRA']],
    ];

    private array $consultas = [];

    private function nombres(): SigaNombres
    {
        return new SigaNombres(function (string $sql): array {
            $this->consultas[] = $sql;
            preg_match('/FROM dbo\.(\w+)/', $sql, $m);

            return array_map(fn (array $f) => (object) $f, self::CATALOGOS[$m[1]] ?? []);
        });
    }

    private function fila(array $valores = []): object
    {
        return (object) ($valores + [
            'sec_ejec' => '1372', 'sede' => '6', 'pliego' => '547',
            'ano_eje' => '2026', 'centro_costo' => '01.07.10',
            'empleado_final' => '20738614', 'empleado' => '01334485',
            'tipo_ubicac' => '105', 'cod_ubicac' => '103',
            'tipo_bien' => 'B', 'grupo_bien' => '74', 'clase_bien' => '08', 'familia_bien' => '0500',
            'estado_conserv' => '5', 'estado_conserv_fin' => '7',
            'tipo_mov_ingr' => 'I', 'tipo_tran_ingr' => '1',
        ]);
    }

    public function test_pone_el_nombre_de_cada_codigo(): void
    {
        [$fila] = $this->nombres()->completar([$this->fila()]);

        $this->assertSame('SEDE FUNDO DON LUIS', $fila->sede_nombre);
        $this->assertSame('ESCUELA PROFESIONAL DE ADMINISTRACION', $fila->centro_costo_nombre);
        $this->assertSame('PEREZ PEREZ JUAN', $fila->empleado_final_nombre);
        $this->assertSame('GOMEZ GOMEZ ANA', $fila->empleado_nombre);
        $this->assertSame('SEDE CNI - PISO 01 - SL021 - AMBIENTE PARA DOCENTES', $fila->ubicac_fisica);
        $this->assertSame('COMPUTADORA PORTATIL', $fila->familia_nombre);
        $this->assertSame('Nuevo', $fila->estado_conserv_nombre);
        $this->assertSame('RAEE', $fila->estado_conserv_fin_nombre);
        $this->assertSame('INGRESO POR COMPRA', $fila->forma_ingreso);
    }

    public function test_un_codigo_sin_fila_en_su_catalogo_deja_el_nombre_vacio(): void
    {
        [$fila] = $this->nombres()->completar([$this->fila(['sede' => '9', 'empleado' => null])]);

        $this->assertNull($fila->sede_nombre);
        $this->assertNull($fila->empleado_nombre);
        $this->assertNull($fila->marca_nombre); // catálogo sin filas en esta prueba
    }

    public function test_los_codigos_numericos_se_comparan_sin_ceros_ni_decimales(): void
    {
        $this->assertSame(SigaNombres::clave(['8', 'B']), SigaNombres::clave(['08', 'B']));
        $this->assertSame(SigaNombres::clave([105, '103']), SigaNombres::clave(['105', '103.0']));
        $this->assertNotSame(SigaNombres::clave(['01.07.10']), SigaNombres::clave(['010710']));
    }

    public function test_cada_catalogo_se_lee_una_sola_vez(): void
    {
        $this->nombres()->completar([$this->fila(), $this->fila(['empleado_final' => '01334485'])]);

        // SIG_PERSONAL y MP_ESTADO sirven a dos columnas cada uno: no se leen dos veces.
        $this->assertSame(count(array_unique($this->consultas)), count($this->consultas));
        $this->assertCount(count(array_unique(array_column(SigaNombres::CATALOGOS, 0))), $this->consultas);
    }
}
