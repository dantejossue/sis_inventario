<?php

namespace Tests\Feature\CargaInicial;

use App\Services\CargaInicial\CargaInicialImportador;
use App\Services\CargaInicial\CargaInicialPlantilla;
use App\Services\CargaInicial\HojasCargaInicial as H;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Excel de carga inicial de catálogos: plantilla con lo que hay en GAPTI e
 * importación que crea o actualiza (nunca borra), todo o nada.
 */
class CargaInicialTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private string $archivo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->archivo = tempnam(sys_get_temp_dir(), 'carga') . '.xlsx';
    }

    protected function tearDown(): void
    {
        @unlink($this->archivo);
        parent::tearDown();
    }

    /** Excel con las hojas dadas (columna => valor); las demás no se incluyen. */
    private function excel(array $hojas): string
    {
        $libro = new Spreadsheet();
        $libro->removeSheetByIndex(0);
        foreach ($hojas as $nombre => $filas) {
            $hoja = $libro->createSheet();
            $hoja->setTitle($nombre);
            foreach (H::COLUMNAS[$nombre] as $i => $columna) {
                $hoja->setCellValue([$i + 1, 1], $columna);
                foreach ($filas as $n => $fila) {
                    $valor = $fila[H::nombreColumna($columna)] ?? null;
                    if ($valor !== null) {
                        $hoja->setCellValue([$i + 1, $n + 2], $valor);
                    }
                }
            }
        }
        (new Xlsx($libro))->save($this->archivo);

        return $this->archivo;
    }

    private function importar(array $hojas, bool $prueba = false): array
    {
        return (new CargaInicialImportador())->importar($this->excel($hojas), $prueba);
    }

    private function mensajes(array $resultado, string $tipo = 'errores'): string
    {
        return implode(' | ', array_column($resultado[$tipo], 'mensaje'));
    }

    public function test_exportar_e_importar_sin_cambios_no_cambia_nada(): void
    {
        $this->crearCatalogosSiga();
        $idDep = DB::table('dependencias')->insertGetId(['nombre_dependencia' => 'OFICINA DE TI']);
        $idSd = DB::table('sede_dependencia')->insertGetId(['id_sede' => $this->idSedePrincipal, 'id_dependencia' => $idDep]);
        DB::table('colaboradores')->where('id_colaborador', $this->idColaborador)->update([
            'id_sede_dependencia' => $idSd, 'fecha_ingreso' => '2024-03-15', 'nro_movil' => '987654321',
        ]);
        $piso = $this->crearUbicacion($this->idSedePrincipal, 'PISO  01', ['tipo' => 'PISO']); // espacio doble a propósito
        $this->crearUbicacion($this->idSedePrincipal, 'SALON 101', ['tipo' => 'AULA', 'id_ubicacion_padre' => $piso]);

        (new CargaInicialPlantilla())->generar($this->archivo);
        $resultado = (new CargaInicialImportador())->importar($this->archivo);

        $this->assertSame([], $resultado['errores'], $this->mensajes($resultado));
        foreach ($resultado['conteo'] as $hoja => $c) {
            $this->assertSame(0, $c['creados'] + $c['actualizados'], "La hoja {$hoja} no debía cambiar.");
        }
    }

    public function test_crea_sedes_dependencias_arbol_de_ubicaciones_y_colaboradores(): void
    {
        $resultado = $this->importar([
            H::SEDES => [['NOMBRE' => 'HUALCARA', 'CÓDIGO SIGA' => '7-547', 'ESTADO' => 'ACTIVO']],
            H::DEPENDENCIAS => [['NOMBRE' => 'CEPRE', 'ESTADO' => 'ACTIVO']],
            H::SEDE_DEPENDENCIA => [['SEDE' => 'HUALCARA', 'DEPENDENCIA' => 'CEPRE', 'ESTADO' => 'ACTIVO']],
            // Hijos antes que padres a propósito: el orden lo arregla el importador.
            H::UBICACIONES => [
                ['SEDE' => 'HUALCARA', 'UBICACIÓN SUPERIOR' => 'PABELLON CEPRE > PISO 01', 'NOMBRE' => 'SALON 01', 'TIPO' => 'aula', 'ESTADO' => 'ACTIVO'],
                ['SEDE' => 'HUALCARA', 'UBICACIÓN SUPERIOR' => 'PABELLON CEPRE', 'NOMBRE' => 'PISO 01', 'TIPO' => 'PISO', 'ESTADO' => 'ACTIVO'],
                ['SEDE' => 'HUALCARA', 'NOMBRE' => 'PABELLON CEPRE', 'TIPO' => 'PABELLON', 'ESTADO' => 'ACTIVO'],
            ],
            H::COLABORADORES => [[
                'DNI' => 1234567, 'APELLIDO PATERNO' => 'QUISPE', 'NOMBRES' => 'ANA', 'SEDE' => 'hualcara',
                'DEPENDENCIA' => 'Cepre', 'CONDICIÓN LABORAL' => 'contrato-cas', 'FECHA INGRESO' => '01/02/2025', 'ESTADO' => 'ACTIVO',
            ]],
        ]);

        $this->assertSame([], $resultado['errores'], $this->mensajes($resultado));
        $this->assertTrue($resultado['aplicado']);

        $pabellon = DB::table('ubicaciones')->where('nombre', 'PABELLON CEPRE')->first();
        $piso = DB::table('ubicaciones')->where('nombre', 'PISO 01')->first();
        $salon = DB::table('ubicaciones')->where('nombre', 'SALON 01')->first();
        $this->assertNull($pabellon->id_ubicacion_padre);
        $this->assertSame($pabellon->id_ubicacion, $piso->id_ubicacion_padre);
        $this->assertSame($piso->id_ubicacion, $salon->id_ubicacion_padre);
        $this->assertSame('AULA', $salon->tipo);

        $colaborador = DB::table('colaboradores')->where('nro_documento', '01234567')->first();
        $this->assertNotNull($colaborador, 'El DNI que Excel volvió número recupera el cero.');
        $this->assertSame('Contrato-CAS', $colaborador->tipo_colaborador);
        $this->assertSame('2025-02-01', $colaborador->fecha_ingreso);
        $this->assertSame(
            DB::table('sede_dependencia')->value('id_sede_dependencia'),
            $colaborador->id_sede_dependencia,
        );
    }

    public function test_actualiza_por_id_y_acepta_el_nombre_anterior_de_una_sede_renombrada(): void
    {
        $id = $this->crearSede('FUNDO DON LUIS', '6-547');

        $resultado = $this->importar([
            H::SEDES => [['ID' => $id, 'NOMBRE' => 'SAN LUIS (FUNDO DON LUIS)', 'CÓDIGO SIGA' => '6-547', 'ESTADO' => 'ACTIVO']],
            H::UBICACIONES => [['SEDE' => 'FUNDO DON LUIS', 'NOMBRE' => 'PABELLON AGRONOMIA', 'TIPO' => 'PABELLON', 'ESTADO' => 'ACTIVO']],
        ]);

        $this->assertSame([], $resultado['errores'], $this->mensajes($resultado));
        $this->assertSame('SAN LUIS (FUNDO DON LUIS)', DB::table('sedes')->where('id_sede', $id)->value('nombre_sede'));
        $this->assertSame(1, DB::table('sedes')->count(), 'Renombra, no crea otra.');
        $this->assertSame($id, DB::table('ubicaciones')->where('nombre', 'PABELLON AGRONOMIA')->value('id_sede'));
    }

    public function test_sin_id_busca_por_nombre_y_actualiza_en_vez_de_duplicar(): void
    {
        $id = $this->crearSede('LUNAHUANA', '5-547');

        $resultado = $this->importar([
            H::SEDES => [['NOMBRE' => 'Lunahuaná', 'DIRECCIÓN' => 'Av. Principal s/n', 'CÓDIGO SIGA' => '5-547', 'ESTADO' => 'ACTIVO']],
        ]);

        $this->assertSame([], $resultado['errores'], $this->mensajes($resultado));
        $this->assertSame(1, $resultado['conteo'][H::SEDES]['actualizados']);
        $this->assertSame('Av. Principal s/n', DB::table('sedes')->where('id_sede', $id)->value('ubicacion'));
        $this->assertSame(1, DB::table('sedes')->count());
    }

    public function test_un_error_no_deja_nada_cargado(): void
    {
        $resultado = $this->importar([
            H::SEDES => [['NOMBRE' => 'CHINCHA', 'ESTADO' => 'ACTIVO']],
            H::UBICACIONES => [['SEDE' => 'CHINCHA', 'UBICACIÓN SUPERIOR' => 'NO EXISTE', 'NOMBRE' => 'AULA 1', 'TIPO' => 'AULA', 'ESTADO' => 'ACTIVO']],
        ]);

        $this->assertFalse($resultado['aplicado']);
        $this->assertStringContainsString('No existe la UBICACIÓN SUPERIOR "NO EXISTE"', $this->mensajes($resultado));
        $this->assertSame([H::UBICACIONES, 2], [$resultado['errores'][0]['hoja'], $resultado['errores'][0]['fila']], 'Indica hoja y fila del Excel.');
        $this->assertSame(0, DB::table('sedes')->count(), 'La sede válida tampoco se guarda.');
    }

    public function test_dry_run_reporta_pero_no_guarda(): void
    {
        $resultado = $this->importar([H::SEDES => [['NOMBRE' => 'CHINCHA', 'ESTADO' => 'ACTIVO']]], prueba: true);

        $this->assertSame([], $resultado['errores']);
        $this->assertSame(1, $resultado['conteo'][H::SEDES]['creados']);
        $this->assertFalse($resultado['aplicado']);
        $this->assertSame(0, DB::table('sedes')->count());
    }

    public function test_no_permite_meter_una_ubicacion_dentro_de_su_propia_hija(): void
    {
        $sede = $this->crearSede('CASA DE LA CULTURA', '2-547');
        $pabellon = $this->crearUbicacion($sede, 'PABELLON A', ['tipo' => 'PABELLON']);
        $this->crearUbicacion($sede, 'PISO 01', ['tipo' => 'PISO', 'id_ubicacion_padre' => $pabellon]);

        $resultado = $this->importar([
            H::UBICACIONES => [['ID' => $pabellon, 'SEDE' => 'CASA DE LA CULTURA', 'UBICACIÓN SUPERIOR' => 'PABELLON A › PISO 01',
                'NOMBRE' => 'PABELLON A', 'TIPO' => 'PABELLON', 'ESTADO' => 'ACTIVO']],
        ]);

        $this->assertStringContainsString('no puede quedar dentro de sí misma', $this->mensajes($resultado));
        $this->assertNull(DB::table('ubicaciones')->where('id_ubicacion', $pabellon)->value('id_ubicacion_padre'));
    }

    public function test_validaciones_de_fila(): void
    {
        $resultado = $this->importar([
            H::SEDES => [
                ['ID' => 999, 'NOMBRE' => 'X', 'ESTADO' => 'ACTIVO'],
                ['NOMBRE' => 'Y', 'ESTADO' => 'VIGENTE'],
                ['NOMBRE' => 'Z', 'CÓDIGO SIGA' => 'ABC', 'ESTADO' => 'ACTIVO'],
                ['NOMBRE' => 'W', 'ESTADO' => 'ACTIVO'],
                ['NOMBRE' => ' w ', 'ESTADO' => 'ACTIVO'],
            ],
            H::COLABORADORES => [
                ['DNI' => '123', 'APELLIDO PATERNO' => 'A', 'NOMBRES' => 'B', 'CONDICIÓN LABORAL' => 'Nombrado', 'ESTADO' => 'ACTIVO'],
                ['DNI' => '12345678', 'APELLIDO PATERNO' => 'A', 'NOMBRES' => 'B', 'SEDE' => 'W', 'CONDICIÓN LABORAL' => 'Nombrado', 'ESTADO' => 'ACTIVO'],
                ['DNI' => '87654321', 'APELLIDO PATERNO' => 'A', 'NOMBRES' => 'B', 'CONDICIÓN LABORAL' => 'Practicante', 'FECHA INGRESO' => '31/02/2025', 'ESTADO' => 'ACTIVO'],
            ],
        ]);

        $mensajes = $this->mensajes($resultado);
        $this->assertStringContainsString('El ID 999 no existe', $mensajes);
        $this->assertStringContainsString('ESTADO vacío o no válido ("VIGENTE")', $mensajes);
        $this->assertStringContainsString('CÓDIGO SIGA "ABC" no válido', $mensajes);
        $this->assertStringContainsString('se repite: ya está en la fila 5', $mensajes);
        $this->assertStringContainsString('DNI vacío o no válido ("123")', $mensajes);
        $this->assertStringContainsString('SEDE y DEPENDENCIA van juntas', $mensajes);
        $this->assertStringContainsString('CONDICIÓN LABORAL vacía o no válida', $mensajes);
        $this->assertSame(0, DB::table('sedes')->count());
    }

    public function test_una_dependencia_que_falta_en_la_sede_se_agrega_con_aviso(): void
    {
        $resultado = $this->importar([
            H::SEDES => [['NOMBRE' => 'SAN AGUSTIN', 'ESTADO' => 'ACTIVO']],
            H::DEPENDENCIAS => [['NOMBRE' => 'OFICINA DE TECNOLOGIAS DE LA INFORMACION', 'ESTADO' => 'ACTIVO']],
            H::COLABORADORES => [[
                'DNI' => '45678912', 'APELLIDO PATERNO' => 'RAMOS', 'NOMBRES' => 'LUIS', 'SEDE' => 'SAN AGUSTIN',
                'DEPENDENCIA' => 'OFICINA DE TECNOLOGIAS DE LA INFORMACION', 'CONDICIÓN LABORAL' => 'Nombrado', 'ESTADO' => 'ACTIVO',
            ]],
        ]);

        $this->assertSame([], $resultado['errores'], $this->mensajes($resultado));
        $this->assertSame(1, DB::table('sede_dependencia')->count());
        $this->assertStringContainsString('Se agregó la dependencia', $this->mensajes($resultado, 'avisos'));
    }

    public function test_corregir_un_nombre_en_su_hoja_lo_actualiza_en_las_demas(): void
    {
        $this->crearCatalogosSiga();
        $idDep = DB::table('dependencias')->insertGetId(['nombre_dependencia' => 'OFICNA DE TI']);
        $idSd = DB::table('sede_dependencia')->insertGetId(['id_sede' => $this->idSedePrincipal, 'id_dependencia' => $idDep]);
        DB::table('colaboradores')->where('id_colaborador', $this->idColaborador)->update(['id_sede_dependencia' => $idSd]);
        (new CargaInicialPlantilla())->generar($this->archivo);

        // Se corrigen los nombres solo en las hojas Sedes y Dependencias.
        $libro = IOFactory::load($this->archivo);
        $libro->getSheetByName(H::DEPENDENCIAS)->setCellValue('B2', 'OFICINA DE TI');
        $libro->getSheetByName(H::SEDES)->setCellValue('B2', 'SEDE CENTRAL');
        (new Xlsx($libro))->save($this->archivo);

        $libro = IOFactory::load($this->archivo);
        $this->assertSame('OFICINA DE TI', $libro->getSheetByName(H::SEDE_DEPENDENCIA)->getCell('C2')->getCalculatedValue());
        $this->assertSame('SEDE CENTRAL', $libro->getSheetByName(H::SEDE_DEPENDENCIA)->getCell('B2')->getCalculatedValue());
        $this->assertSame('SEDE CENTRAL', $libro->getSheetByName(H::UBICACIONES)->getCell('B2')->getCalculatedValue());
        $this->assertSame('OFICINA DE TI', $libro->getSheetByName(H::COLABORADORES)->getCell('G2')->getCalculatedValue());

        $resultado = (new CargaInicialImportador())->importar($this->archivo);

        $this->assertSame([], $resultado['errores'], $this->mensajes($resultado));
        $this->assertSame('OFICINA DE TI', DB::table('dependencias')->where('id_dependencia', $idDep)->value('nombre_dependencia'));
        $this->assertSame(1, $resultado['conteo'][H::DEPENDENCIAS]['actualizados']);
        $this->assertSame(0, $resultado['conteo'][H::SEDE_DEPENDENCIA]['actualizados'] + $resultado['conteo'][H::SEDE_DEPENDENCIA]['creados']);
        $this->assertSame($idSd, DB::table('colaboradores')->where('id_colaborador', $this->idColaborador)->value('id_sede_dependencia'));
    }

    public function test_un_excel_de_otra_base_no_se_carga(): void
    {
        $this->crearSede('HUALCARA', '7-547');
        (new CargaInicialPlantilla())->generar($this->archivo);
        config(['app.url' => 'https://otro-servidor.example']);

        $resultado = (new CargaInicialImportador())->importar($this->archivo);
        $this->assertStringContainsString('se generó en otra base de datos', $this->mensajes($resultado));
        $this->assertFalse($resultado['aplicado']);

        $forzado = (new CargaInicialImportador())->importar($this->archivo, ignorarOrigen: true);
        $this->assertSame([], $forzado['errores'], 'Con --ignorar-origen se acepta (copia exacta de la base).');
    }

    public function test_la_plantilla_sin_ids_se_carga_en_otra_base_enlazando_por_nombre_y_ruta(): void
    {
        $this->crearCatalogosSiga();
        $idDep = DB::table('dependencias')->insertGetId(['nombre_dependencia' => 'OFICINA DE TI']);
        $idSd = DB::table('sede_dependencia')->insertGetId(['id_sede' => $this->idSedePrincipal, 'id_dependencia' => $idDep]);
        DB::table('colaboradores')->where('id_colaborador', $this->idColaborador)->update(['id_sede_dependencia' => $idSd]);
        $piso = $this->crearUbicacion($this->idSedePrincipal, 'PISO 01', ['tipo' => 'PISO']);
        $this->crearUbicacion($this->idSedePrincipal, 'SALON 101', ['tipo' => 'AULA', 'id_ubicacion_padre' => $piso]);

        (new CargaInicialPlantilla())->generar($this->archivo, sinIds: true);
        $hoja = IOFactory::load($this->archivo)->getSheetByName(H::COLABORADORES);
        $this->assertNull($hoja->getCell('A2')->getValue(), 'Sin ID.');
        $this->assertSame('OFICINA DE TI', $hoja->getCell('G2')->getValue(), 'La dependencia va como texto, no como fórmula.');

        // Otra base: el Excel no trae ID, así que se acepta y cada fila se enlaza por nombre / ruta.
        config(['app.url' => 'https://otro-servidor.example']);
        $resultado = (new CargaInicialImportador())->importar($this->archivo);

        $this->assertSame([], $resultado['errores'], $this->mensajes($resultado));
        foreach ($resultado['conteo'] as $nombre => $c) {
            $this->assertSame(0, $c['creados'], "La hoja {$nombre} no debía duplicar nada.");
        }
    }

    public function test_la_superior_elegida_de_la_lista_trae_la_sede_y_debe_ser_la_misma(): void
    {
        $resultado = $this->importar([
            H::SEDES => [['NOMBRE' => 'HUALCARA', 'ESTADO' => 'ACTIVO'], ['NOMBRE' => 'SAN AGUSTIN', 'ESTADO' => 'ACTIVO']],
            H::UBICACIONES => [
                ['SEDE' => 'HUALCARA', 'UBICACIÓN SUPERIOR' => 'HUALCARA › EDIFICIO CEPRE', 'NOMBRE' => 'PISO 01', 'TIPO' => 'PISO', 'ESTADO' => 'ACTIVO'],
                ['SEDE' => 'HUALCARA', 'NOMBRE' => 'EDIFICIO CEPRE', 'TIPO' => 'EDIFICIO', 'ESTADO' => 'ACTIVO'],
                ['SEDE' => 'SAN AGUSTIN', 'UBICACIÓN SUPERIOR' => 'HUALCARA › EDIFICIO CEPRE', 'NOMBRE' => 'PISO 02', 'TIPO' => 'PISO', 'ESTADO' => 'ACTIVO'],
            ],
        ]);

        $this->assertStringContainsString('es de otra sede', $this->mensajes($resultado));
        $this->assertCount(1, $resultado['errores'], $this->mensajes($resultado));

        unset($resultado);
        $ok = $this->importar([
            H::SEDES => [['NOMBRE' => 'HUALCARA', 'ESTADO' => 'ACTIVO']],
            H::UBICACIONES => [
                ['SEDE' => 'HUALCARA', 'UBICACIÓN SUPERIOR' => 'HUALCARA › EDIFICIO CEPRE', 'NOMBRE' => 'PISO 01', 'TIPO' => 'PISO', 'ESTADO' => 'ACTIVO'],
                ['SEDE' => 'HUALCARA', 'NOMBRE' => 'EDIFICIO CEPRE', 'TIPO' => 'EDIFICIO', 'ESTADO' => 'ACTIVO'],
            ],
        ]);
        $this->assertSame([], $ok['errores'], $this->mensajes($ok));
        $this->assertSame(
            DB::table('ubicaciones')->where('nombre', 'EDIFICIO CEPRE')->value('id_ubicacion'),
            DB::table('ubicaciones')->where('nombre', 'PISO 01')->value('id_ubicacion_padre'),
        );
    }

    public function test_la_plantilla_arma_la_ruta_completa_y_la_ofrece_como_superior(): void
    {
        $sede = $this->crearSede('HUALCARA', '7-547');
        $edificio = $this->crearUbicacion($sede, 'EDIFICIO CEPRE', ['tipo' => 'EDIFICIO']);
        $this->crearUbicacion($sede, 'PISO 01', ['tipo' => 'PISO', 'id_ubicacion_padre' => $edificio]);
        (new CargaInicialPlantilla())->generar($this->archivo);

        $hoja = IOFactory::load($this->archivo)->getSheetByName(H::UBICACIONES);
        $this->assertSame('HUALCARA › EDIFICIO CEPRE', $hoja->getCell('E2')->getCalculatedValue());
        $this->assertSame('HUALCARA › EDIFICIO CEPRE', $hoja->getCell('C3')->getValue(), 'La superior se exporta con la sede.');
        $this->assertSame('HUALCARA › EDIFICIO CEPRE › PISO 01', $hoja->getCell('E3')->getCalculatedValue());
        $this->assertSame("'Ubicaciones'!\$E\$2:\$E\$3000", $hoja->getCell('C2')->getDataValidation()->getFormula1());
    }

    public function test_unir_una_copia_pasa_sus_bienes_y_deja_su_codigo_como_alias(): void
    {
        $this->crearCatalogosSiga(); // OFICINA A (100-1) y OFICINA B (100-2): B es copia de A.
        $fila = $this->filaEspejo($this->ambiente('100-2', 'OFICINA B'));
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $activo = $this->activoSiga($fila);
        $activo->update(['id_ubicacion_actual' => $this->idUbicacionB]);

        $resultado = $this->importar([
            H::SEDES => [['NOMBRE' => 'SEDE PRINCIPAL', 'CÓDIGO SIGA' => '1-547', 'ESTADO' => 'ACTIVO']],
            H::UBICACIONES => [
                ['ID' => $this->idUbicacionA, 'SEDE' => 'SEDE PRINCIPAL', 'NOMBRE' => 'OFICINA A', 'TIPO' => 'OFICINA', 'CÓDIGO SIGA' => '100-1', 'ESTADO' => 'ACTIVO'],
                ['ID' => $this->idUbicacionB, 'SEDE' => 'SEDE PRINCIPAL', 'NOMBRE' => 'OFICINA A', 'TIPO' => 'OFICINA', 'ESTADO' => 'ACTIVO', 'UNIR A (ID)' => $this->idUbicacionA],
            ],
        ]);

        $this->assertSame([], $resultado['errores'], $this->mensajes($resultado));
        $this->assertSame(1, $resultado['conteo'][H::UBICACIONES]['unidos']);
        $this->assertStringContainsString('su bien pasa ahí', $this->mensajes($resultado, 'avisos'));
        $this->assertSame($this->idUbicacionA, $activo->refresh()->id_ubicacion_actual);
        $this->assertFalse(DB::table('ubicaciones')->where('id_ubicacion', $this->idUbicacionB)->exists());
        $this->assertSame($this->idUbicacionA, $this->snapshotDe($activo)->id_ubicacion_siga);

        // El código de la copia (100-2) sigue resolviendo, ahora a la que se conservó.
        $this->sincronizar();
        $this->assertSame($this->idUbicacionA, $this->snapshotDe($activo)->id_ubicacion_siga);
        $this->assertSame(0, DB::table('siga_pendientes')->where('tipo', 'UBICACION')->where('estado', 'PENDIENTE')->count());
    }

    public function test_unir_rechaza_casos_invalidos(): void
    {
        $sede = $this->crearSede('HUALCARA', '7-547');
        $a = $this->crearUbicacion($sede, 'A');
        $b = $this->crearUbicacion($sede, 'B');
        $c = $this->crearUbicacion($sede, 'C');
        $d = $this->crearUbicacion($sede, 'D');
        $this->crearUbicacion($sede, 'HIJA DE C', ['id_ubicacion_padre' => $c]);

        $resultado = $this->importar([H::UBICACIONES => [
            ['SEDE' => 'HUALCARA', 'NOMBRE' => 'NUEVA', 'TIPO' => 'OFICINA', 'ESTADO' => 'ACTIVO', 'UNIR A (ID)' => $a],
            ['ID' => $b, 'SEDE' => 'HUALCARA', 'NOMBRE' => 'B', 'TIPO' => 'OFICINA', 'ESTADO' => 'ACTIVO', 'UNIR A (ID)' => $c],
            ['ID' => $c, 'SEDE' => 'HUALCARA', 'NOMBRE' => 'C', 'TIPO' => 'OFICINA', 'ESTADO' => 'ACTIVO', 'UNIR A (ID)' => $a],
            ['ID' => $d, 'SEDE' => 'HUALCARA', 'NOMBRE' => 'D', 'TIPO' => 'OFICINA', 'ESTADO' => 'ACTIVO', 'UNIR A (ID)' => 9999],
        ]]);

        $mensajes = $this->mensajes($resultado);
        $this->assertStringContainsString('solo sirve en filas con ID', $mensajes);
        $this->assertStringContainsString('también se une a otra', $mensajes);
        $this->assertStringContainsString('tiene sububicaciones', $mensajes);
        $this->assertStringContainsString('UNIR A (ID) 9999 no existe', $mensajes);
        $this->assertSame(5, DB::table('ubicaciones')->count(), 'No se borró nada.');
    }

    public function test_la_plantilla_trae_listas_y_el_dni_como_texto(): void
    {
        $this->crearCatalogosSiga();
        DB::table('colaboradores')->where('id_colaborador', $this->idColaborador)->update(['nro_documento' => '00012345']);
        (new CargaInicialPlantilla())->generar($this->archivo);

        $libro = IOFactory::load($this->archivo);
        $this->assertSame(['Instrucciones', ...H::ORDEN], $libro->getSheetNames());

        $colaboradores = $libro->getSheetByName(H::COLABORADORES);
        $this->assertSame('00012345', $colaboradores->getCell('B2')->getValue());
        $this->assertSame('list', $colaboradores->getCell('N2')->getDataValidation()->getType(), 'ESTADO con lista.');
    }
}
