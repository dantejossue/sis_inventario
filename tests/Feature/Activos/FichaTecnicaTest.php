<?php

namespace Tests\Feature\Activos;

use App\Models\Activo;
use App\Support\FichaTecnica\FichaTecnica;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Ficha técnica por perfiles: cada categoría tiene un perfil (cómputo, red,
 * impresión…) que define las secciones de la ficha; cada sección se edita
 * por separado y deja historial; la ficha se imprime y se exporta a Excel.
 */
class FichaTecnicaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->actingAs($this->usuarioConRol('OPERADOR'));
    }

    private function registrarActivo(string $categoria, string $codigo = '740899500001'): Activo
    {
        $this->post(route('activos.store'), [
            'id_categoria' => $this->idCategoria($categoria),
            'id_marca' => $this->idMarca('HP'),
            'condicion_actual' => 'NUEVO',
            'codigo_patrimonial' => $codigo,
            'numero_serie' => 'SERIE' . $codigo,
            'id_responsable_actual' => $this->idColaborador,
            'id_ubicacion_actual' => $this->idUbicacionA,
        ])->assertSessionHasNoErrors();

        return Activo::where('codigo_patrimonial', $codigo)->sole();
    }

    private function perfilDe(string $categoria): ?string
    {
        return DB::table('categoria_activo')->where('nombre', $categoria)->value('perfil_tecnico');
    }

    public function test_la_migracion_asigna_el_perfil_segun_la_categoria(): void
    {
        $this->assertSame('COMPUTO', $this->perfilDe('CPU'));
        $this->assertSame('COMPUTO', $this->perfilDe('Laptop'));
        $this->assertSame('RED', $this->perfilDe('Red'));
        $this->assertSame('IMPRESION', $this->perfilDe('Impresora'));
        $this->assertSame('ALMACENAMIENTO', $this->perfilDe('Almacenamiento'));
        $this->assertNull($this->perfilDe('Monitor'));
        $this->assertNull($this->perfilDe('UPS/Proteccion de energia'));
    }

    public function test_guarda_una_seccion_y_registra_lo_que_cambio(): void
    {
        $activo = $this->registrarActivo('CPU');

        $this->put(route('activos.ficha-tecnica.update', [$activo->id_activo, 'hardware']), [
            'procesador' => ' Intel Core i5-8500T ',
            'memoria_ram' => '8 GB',
            'tipo_almacenamiento' => 'SSD',
        ])->assertRedirect(route('activos.ver', $activo->id_activo) . '#tab-tecnico')
            ->assertSessionHas('ficha_ok', 'Hardware: cambios guardados.');

        $tecnico = DB::table('activo_tecnico')->where('id_activo', $activo->id_activo)->sole();
        $this->assertSame('Intel Core i5-8500T', $tecnico->procesador);
        $this->assertSame('SSD', $tecnico->tipo_almacenamiento);

        $auditoria = DB::table('auditoria_cambios')->where('entidad_tipo', FichaTecnica::ENTIDAD_AUDITORIA)->sole();
        $this->assertSame('Hardware', $auditoria->motivo);
        $this->assertSame(['procesador' => 'Intel Core i5-8500T', 'memoria_ram' => '8 GB', 'tipo_almacenamiento' => 'SSD'], json_decode($auditoria->valores_nuevos, true));

        // Guardar lo mismo no deja otra entrada en el historial.
        $this->put(route('activos.ficha-tecnica.update', [$activo->id_activo, 'hardware']), [
            'procesador' => 'Intel Core i5-8500T', 'memoria_ram' => '8 GB', 'tipo_almacenamiento' => 'SSD',
        ])->assertSessionHas('ficha_ok', 'Sin cambios en Hardware.');
        $this->assertSame(1, DB::table('auditoria_cambios')->where('entidad_tipo', FichaTecnica::ENTIDAD_AUDITORIA)->count());

        $this->get(route('activos.ver', $activo->id_activo))->assertOk()
            ->assertSee('Intel Core i5-8500T')
            ->assertSee('Sistema y licencias')
            ->assertSee('Historial técnico');
    }

    public function test_los_campos_propios_del_perfil_van_a_atributos(): void
    {
        $activo = $this->registrarActivo('Impresora');

        $this->put(route('activos.ficha-tecnica.update', [$activo->id_activo, 'consumibles']), [
            'modelo_consumible' => 'TK-3190',
            'contador_paginas' => '125000',
            'fecha_contador' => '2026-12-01',
        ])->assertSessionHasNoErrors();
        $this->put(route('activos.ficha-tecnica.update', [$activo->id_activo, 'impresion']), [
            'tecnologia_impresion' => 'LASER',
            'impresion_color' => '0',
        ])->assertSessionHasNoErrors();

        $atributos = json_decode(DB::table('activo_tecnico')->where('id_activo', $activo->id_activo)->value('atributos'), true);
        ksort($atributos);
        $this->assertSame(['contador_paginas' => 125000, 'fecha_contador' => '2026-12-01', 'impresion_color' => false, 'modelo_consumible' => 'TK-3190', 'tecnologia_impresion' => 'LASER'], $atributos);

        $this->get(route('activos.ver', $activo->id_activo))->assertOk()
            ->assertSee('Consumibles y contador')
            ->assertSee('125 000 páginas')
            ->assertSee('Láser')
            ->assertDontSee('Sistema y licencias');

        // Vaciar un campo lo quita de atributos.
        $this->put(route('activos.ficha-tecnica.update', [$activo->id_activo, 'consumibles']), [
            'modelo_consumible' => '', 'contador_paginas' => '125000', 'fecha_contador' => '2026-12-01',
        ]);
        $atributos = json_decode(DB::table('activo_tecnico')->where('id_activo', $activo->id_activo)->value('atributos'), true);
        $this->assertArrayNotHasKey('modelo_consumible', $atributos);
    }

    public function test_valida_cada_campo_y_no_guarda_si_hay_errores(): void
    {
        $activo = $this->registrarActivo('Impresora');

        $this->put(route('activos.ficha-tecnica.update', [$activo->id_activo, 'consumibles']), [
            'modelo_consumible' => 'TK-3190',
            'contador_paginas' => '-5',
            'fecha_contador' => '2999-01-01',
        ])->assertRedirect(route('activos.ver', $activo->id_activo) . '#tab-tecnico')
            ->assertSessionHasErrors(['contador_paginas', 'fecha_contador'], null, 'ficha')
            ->assertSessionHas('editar_seccion_tecnica', 'consumibles');

        $this->assertNull(DB::table('activo_tecnico')->where('id_activo', $activo->id_activo)->value('atributos'));
    }

    public function test_solo_se_editan_secciones_del_perfil(): void
    {
        $cpu = $this->registrarActivo('CPU');
        $this->put(route('activos.ficha-tecnica.update', [$cpu->id_activo, 'consumibles']), ['contador_paginas' => 10])->assertNotFound();

        $monitor = $this->registrarActivo('Monitor', '740899500002');
        $this->put(route('activos.ficha-tecnica.update', [$monitor->id_activo, 'hardware']), ['procesador' => 'x'])->assertNotFound();
        $this->get(route('activos.ver', $monitor->id_activo))->assertOk()->assertDontSee('id="tab-tecnico"', false);
    }

    public function test_imprime_la_ficha(): void
    {
        $activo = $this->registrarActivo('CPU');
        $this->put(route('activos.ficha-tecnica.update', [$activo->id_activo, 'red']), ['direccion_ip' => '10.10.20.41', 'conexion_red' => 'CABLEADA']);

        $this->get(route('activos.ficha-tecnica.imprimir', $activo->id_activo))->assertOk()
            ->assertSee('Ficha técnica')
            ->assertSee('740899500001')
            ->assertSee('10.10.20.41')
            ->assertSee('Cableada');
    }

    public function test_el_excel_tiene_una_hoja_por_perfil_con_sus_campos(): void
    {
        $cpu = $this->registrarActivo('CPU');
        $this->put(route('activos.ficha-tecnica.update', [$cpu->id_activo, 'hardware']), ['procesador' => 'Intel Core i5-8500T']);
        $impresora = $this->registrarActivo('Impresora', '740899500002');
        $this->put(route('activos.ficha-tecnica.update', [$impresora->id_activo, 'consumibles']), ['contador_paginas' => 125000]);

        $respuesta = $this->get(route('reportes.fichas-tecnicas.excel'))->assertOk();
        $archivo = tempnam(sys_get_temp_dir(), 'fichas') . '.xlsx';
        file_put_contents($archivo, $respuesta->streamedContent());
        $libro = IOFactory::load($archivo);
        @unlink($archivo);

        $this->assertContains('Cómputo', $libro->getSheetNames());
        $this->assertContains('Impresión', $libro->getSheetNames());

        $computo = $libro->getSheetByName('Cómputo')->toArray();
        $columna = array_search('Procesador', $computo[0], true);
        $this->assertNotFalse($columna);
        $this->assertSame('740899500001', $computo[1][0]);
        $this->assertSame('Intel Core i5-8500T', $computo[1][$columna]);

        $impresion = $libro->getSheetByName('Impresión')->toArray();
        $this->assertSame('125 000 páginas', $impresion[1][array_search('Contador de páginas', $impresion[0], true)]);

        // Solo un perfil.
        $this->get(route('reportes.fichas-tecnicas.excel', ['perfil' => 'RED']))->assertOk();
        $this->get(route('reportes.fichas-tecnicas.excel', ['perfil' => 'OTRO']))->assertNotFound();
    }

    public function test_el_perfil_se_asigna_en_catalogos(): void
    {
        $this->actingAs($this->usuarioConRol('ADMINISTRADOR'));
        $ups = DB::table('categoria_activo')->where('nombre', 'UPS/Proteccion de energia')->value('id_categoria');

        $this->putJson(route('categorias.update', $ups), ['nombre' => 'UPS/Proteccion de energia', 'perfil_tecnico' => 'ENERGIA'])
            ->assertOk()->assertJsonPath('data.perfil_tecnico_nombre', 'Energía');
        $this->assertSame('ENERGIA', $this->perfilDe('UPS/PROTECCION DE ENERGIA'));

        $this->putJson(route('categorias.update', $ups), ['nombre' => 'UPS', 'perfil_tecnico' => 'NADA'])
            ->assertStatus(422)->assertJsonValidationErrors('perfil_tecnico');
    }
}
