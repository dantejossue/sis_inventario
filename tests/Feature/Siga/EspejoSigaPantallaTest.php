<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/** Integración SIGA › Espejo SIGA: consulta de la copia de SIGA, solo lectura. */
class EspejoSigaPantallaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private array $vigente;
    private array $baja;
    private array $noUbicado;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();

        $this->vigente = $this->fila([
            'sede' => 6, 'sede_nombre' => 'SEDE FUNDO DON LUIS',
            'centro_costo' => '01.07.10', 'centro_costo_nombre' => 'ESCUELA PROFESIONAL DE ADMINISTRACION',
            'empleado_final_nombre' => 'PEREZ PEREZ JUAN', 'familia_nombre' => 'UNIDAD CENTRAL DE PROCESO',
            'estado_conserv_nombre' => 'Bueno', 'flag_ubica' => '1', 'fecha_alta' => '2022-09-12 00:00:00',
            'valor_compra' => '7407.17', 'vida_util' => '4.000000',
        ]);
        $this->baja = $this->fila(['estado' => '2', 'nro_mov_baja' => 99, 'estado_conserv_baja' => '7', 'causal_baja_nombre' => 'RAEE']);
        $this->noUbicado = $this->fila(['flag_ubica' => '0', 'nro_serie' => 'SERIE-PERDIDA']);
        $this->cargarEspejo($this->vigente, $this->baja, $this->noUbicado);
        $this->sincronizar();

        // Un bien que entró en la copia después de la última sincronización.
        \Illuminate\Support\Facades\DB::table('siga_patrimonio_ti')->insert($this->fila(['codigo_activo' => '740899500999']));

        $this->actingAs($this->usuarioConRol('ADMINISTRADOR'));
    }

    /** Fila con todas las columnas del espejo (las que no se dan, en null). */
    private function fila(array $valores): array
    {
        return $this->filaSigaCompleta($valores) + ['extraido_en' => now()];
    }

    public function test_las_pestanas_filtran_y_cuentan(): void
    {
        $respuesta = $this->get(route('siga.espejo.index'))->assertOk();
        $this->assertSame(['vigentes' => 3, 'bajas' => 1, 'no_ubicados' => 1, 'fuera' => 0, 'sin_activo' => 1, 'todos' => 4], $respuesta->viewData('conteos'));
        $this->assertSame(3, $respuesta->viewData('filas')->total());

        $bajas = $this->get(route('siga.espejo.index', ['vista' => 'bajas']))->viewData('filas');
        $this->assertSame([$this->baja['codigo_activo']], collect($bajas->items())->pluck('codigo_activo')->all());

        $noUbicados = $this->get(route('siga.espejo.index', ['vista' => 'no_ubicados']))->viewData('filas');
        $this->assertSame([$this->noUbicado['codigo_activo']], collect($noUbicados->items())->pluck('codigo_activo')->all());

        $sinActivo = $this->get(route('siga.espejo.index', ['vista' => 'sin_activo']))->viewData('filas');
        $this->assertSame(['740899500999'], collect($sinActivo->items())->pluck('codigo_activo')->all());
    }

    public function test_busca_por_serie_y_por_nombre_del_usuario_final(): void
    {
        $porSerie = $this->get(route('siga.espejo.index', ['q' => 'PERDIDA']))->viewData('filas');
        $this->assertSame([$this->noUbicado['codigo_activo']], collect($porSerie->items())->pluck('codigo_activo')->all());

        $porUsuario = $this->get(route('siga.espejo.index', ['q' => 'perez perez']))->viewData('filas');
        $this->assertSame([$this->vigente['codigo_activo']], collect($porUsuario->items())->pluck('codigo_activo')->all());
    }

    public function test_el_detalle_muestra_codigos_con_nombre_y_como_lo_ve_gapti(): void
    {
        $codigo = "1372-1-{$this->vigente['secuencia']}";
        $activo = $this->activoSiga($this->vigente);

        $this->get(route('siga.espejo.ver', $codigo))
            ->assertOk()
            ->assertSee('6 · SEDE FUNDO DON LUIS')
            ->assertSee('01.07.10 · ESCUELA PROFESIONAL DE ADMINISTRACION')
            ->assertSee('PEREZ PEREZ JUAN')
            ->assertSee('12/09/2022')
            ->assertSee('S/ 7,407.17')
            ->assertSee('4 años')
            ->assertSee('Cómo lo interpretan las reglas de GAPTI')
            ->assertSee('CPU') // categoría por la familia 74-9950
            ->assertSee($activo->codigo_interno)
            ->assertSee(route('activos.ver', $activo->id_activo), false);
    }

    public function test_un_bien_sin_activo_lo_dice(): void
    {
        $codigo = \Illuminate\Support\Facades\DB::table('siga_patrimonio_ti')->where('codigo_activo', '740899500999')->value('codigo_siga');

        $this->get(route('siga.espejo.ver', $codigo))->assertOk()->assertSee('No está registrado en GAPTI');
    }

    public function test_un_codigo_que_no_esta_en_la_copia_da_404(): void
    {
        $this->get(route('siga.espejo.ver', '1372-1-999999'))->assertNotFound();
    }

    public function test_solo_el_administrador_entra(): void
    {
        $this->actingAs($this->usuarioConRol('OPERADOR'));

        $this->get(route('siga.espejo.index'))->assertForbidden();
    }
}
