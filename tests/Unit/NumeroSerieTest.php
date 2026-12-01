<?php

namespace Tests\Unit;

use App\Support\NumeroSerie;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NumeroSerieTest extends TestCase
{
    public function test_normaliza_mayusculas_espacios_y_guiones(): void
    {
        $this->assertSame('ABC123', NumeroSerie::normalizar(' abc-12 3 '));
        $this->assertSame('5CD1234', NumeroSerie::normalizar("5cd\t-1234"));
        $this->assertSame('', NumeroSerie::normalizar(null));
    }

    #[DataProvider('noValidas')]
    public function test_series_que_no_son_validas(?string $serie): void
    {
        $this->assertFalse(NumeroSerie::esValida($serie));
    }

    public static function noValidas(): array
    {
        return [
            'nula' => [null], 'vacía' => [''], 'espacios' => ['   '], 'S/N' => ['s/n'], 'SN' => ['SN'],
            'SIN SERIE' => ['Sin Serie'], 'guion' => ['-'], 'cero' => ['0'], 'S/S' => ['S/S'], 'S/S con espacios' => [' s/s '],
        ];
    }

    public function test_una_serie_real_es_valida(): void
    {
        $this->assertTrue(NumeroSerie::esValida('5CD123456'));
        $this->assertTrue(NumeroSerie::esValida('00'));
    }
}
