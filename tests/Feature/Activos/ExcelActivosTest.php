<?php

namespace Tests\Feature\Activos;

use App\Models\Activo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Importación y exportación Excel con categoría y marca del activo y modelo
 * opcional (fase 2), alineadas con el formulario: código interno generado y
 * serie repetida con aviso.
 */
class ExcelActivosTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private const ENCABEZADOS = [
        'CODIGO_PATRIMONIAL', 'CODIGO_INTERNO', 'NUMERO_SERIE', 'CATEGORIA', 'MARCA', 'MODELO', 'CONDICION',
        'RESPONSABLE_DNI', 'UBICACION_CODIGO', 'CODIGO_SIGA',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        DB::table('ubicaciones')->where('id_ubicacion', $this->idUbicacionA)->update(['codigo' => 'OF-A']);
        $this->actingAs($this->usuarioConRol('OPERADOR'));
    }

    private function fila(array $valores = []): array
    {
        $base = [
            'CODIGO_PATRIMONIAL' => '740899500001',
            'CODIGO_INTERNO' => '',
            'NUMERO_SERIE' => 'MXL0001',
            'CATEGORIA' => 'CPU',
            'MARCA' => 'HP',
            'MODELO' => '',
            'CONDICION' => 'BUENO',
            'RESPONSABLE_DNI' => '00012345',
            'UBICACION_CODIGO' => 'OF-A',
            'CODIGO_SIGA' => '',
        ];

        return array_values(array_replace($base, $valores));
    }

    private function importar(array ...$filas)
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('Plantilla');
        $hoja->fromArray(self::ENCABEZADOS, null, 'A1');
        foreach ($filas as $i => $fila) {
            foreach ($fila as $j => $valor) {
                // Como texto, igual que la plantilla (SBN y DNI conservan sus ceros).
                $hoja->setCellValueExplicit([$j + 1, $i + 2], $valor, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }

        $ruta = tempnam(sys_get_temp_dir(), 'imp') . '.xlsx';
        IOFactory::createWriter($libro, 'Xlsx')->save($ruta);

        return $this->post(route('activos.importar'), [
            'archivo' => new UploadedFile($ruta, 'activos.xlsx', null, null, true),
        ]);
    }

    public function test_importa_con_categoria_y_marca_sin_modelo_y_genera_el_codigo_interno(): void
    {
        $this->importar($this->fila())->assertOk()->assertJsonPath('resumen.creados', 1);

        $activo = Activo::where('codigo_patrimonial', '740899500001')->sole();
        $this->assertSame($this->idCategoria('CPU'), $activo->id_categoria);
        $this->assertSame($this->idMarca('HP'), $activo->id_marca);
        $this->assertNull($activo->id_modelo);
        $this->assertMatchesRegularExpression('/^TI-\d{6}$/', $activo->codigo_interno);
        $this->assertTrue(DB::table('activo_tecnico')->where('id_activo', $activo->id_activo)->exists());
    }

    public function test_el_modelo_debe_ser_de_la_marca(): void
    {
        DB::table('modelo')->insert(['id_marca' => $this->idMarca('LENOVO'), 'nombre' => 'THINKCENTRE M70']);

        $this->importar($this->fila(['MODELO' => 'THINKCENTRE M70']))
            ->assertJsonPath('resumen.creados', 0)
            ->assertJsonPath('errores.0.motivo', fn (string $m) => str_contains($m, "de la marca 'HP'"));

        $this->importar($this->fila(['MODELO' => 'prodesk 400']))->assertJsonPath('resumen.creados', 1);
        $this->assertSame('PRODESK 400', Activo::sole()->modelo->nombre);
    }

    public function test_categoria_o_marca_inexistentes_se_rechazan(): void
    {
        $this->importar(
            $this->fila(['CATEGORIA' => 'NAVE ESPACIAL']),
            $this->fila(['CODIGO_PATRIMONIAL' => '740899500002', 'MARCA' => 'ACME']),
        )->assertJsonPath('resumen.creados', 0)->assertJsonPath('resumen.con_errores', 2);
    }

    public function test_la_categoria_la_decide_la_fila_y_no_el_modelo(): void
    {
        DB::table('modelo')->where('nombre', 'PRODESK 400')->update(['id_categoria' => $this->idCategoria('Laptop')]);

        $this->importar($this->fila(['MODELO' => 'PRODESK 400']))->assertJsonPath('resumen.creados', 1);

        $this->assertSame($this->idCategoria('CPU'), Activo::sole()->id_categoria);
    }

    public function test_una_serie_repetida_se_importa_con_aviso(): void
    {
        $this->importar(
            $this->fila(),
            $this->fila(['CODIGO_PATRIMONIAL' => '740899500002', 'NUMERO_SERIE' => 'mxl-0001']),
        )
            ->assertJsonPath('resumen.creados', 2)
            ->assertJsonPath('resumen.con_avisos', 1)
            ->assertJsonPath('avisos.0.fila', 3);
    }

    public function test_un_codigo_patrimonial_que_no_es_sbn_se_rechaza(): void
    {
        $this->importar($this->fila(['CODIGO_PATRIMONIAL' => '1234-2026']))
            ->assertJsonPath('resumen.creados', 0)
            ->assertJsonPath('errores.0.motivo', fn (string $m) => str_contains($m, '12 dígitos'));
    }

    public function test_un_codigo_siga_repetido_se_rechaza(): void
    {
        $this->importar(
            $this->fila(['CODIGO_SIGA' => '1372-1-700']),
            $this->fila(['CODIGO_PATRIMONIAL' => '740899500002', 'CODIGO_SIGA' => '1372-1-700']),
        )
            ->assertJsonPath('resumen.creados', 1)
            ->assertJsonPath('errores.0.fila', 3)
            ->assertJsonPath('errores.0.motivo', fn (string $m) => str_contains($m, 'CODIGO_SIGA'));
    }

    public function test_la_serie_solo_puede_faltar_si_trae_codigo_siga(): void
    {
        $this->importar(
            $this->fila(['NUMERO_SERIE' => '']),
            $this->fila(['CODIGO_PATRIMONIAL' => '740899500002', 'NUMERO_SERIE' => '', 'CODIGO_SIGA' => '1372-1-99999']),
        )->assertJsonPath('resumen.creados', 1)->assertJsonPath('errores.0.fila', 2);
    }

    public function test_la_plantilla_trae_categoria_y_un_sbn_de_12_digitos(): void
    {
        $respuesta = $this->get(route('activos.importar.plantilla'))->assertOk();

        $ruta = tempnam(sys_get_temp_dir(), 'pla') . '.xlsx';
        file_put_contents($ruta, $respuesta->streamedContent());
        $hoja = IOFactory::load($ruta)->getSheetByName('Plantilla');

        $encabezados = $hoja->rangeToArray('A1:F1')[0];
        $this->assertSame(['CODIGO_PATRIMONIAL', 'CODIGO_INTERNO', 'NUMERO_SERIE', 'CATEGORIA', 'MARCA', 'MODELO'], $encabezados);
        $this->assertMatchesRegularExpression('/^\d{12}$/', (string) $hoja->getCell('A2')->getValue());
    }

    public function test_la_exportacion_usa_la_categoria_y_la_marca_del_activo(): void
    {
        $this->importar($this->fila())->assertJsonPath('resumen.creados', 1);

        $respuesta = $this->get(route('activos.exportar.excel'))->assertOk();
        $ruta = tempnam(sys_get_temp_dir(), 'exp') . '.xlsx';
        file_put_contents($ruta, $respuesta->streamedContent());
        $filas = IOFactory::load($ruta)->getActiveSheet()->toArray();

        $columna = fn (string $nombre) => array_search($nombre, $filas[0], true);
        $fila = collect($filas)->first(fn ($f) => $f[$columna('Código patrimonial')] === '740899500001');
        $this->assertSame('CPU', $fila[$columna('Categoría')]);
        $this->assertSame('HP', $fila[$columna('Marca')]);
        $this->assertNull($fila[$columna('Modelo')]);
    }
}
