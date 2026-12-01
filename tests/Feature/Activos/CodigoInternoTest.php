<?php

namespace Tests\Feature\Activos;

use App\Models\Activo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/** Código interno automático "TI-" + id_activo con 6 dígitos (diagnóstico 2026-11-30, §4.2). */
class CodigoInternoTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private function crearActivo(array $valores = []): Activo
    {
        return Activo::create($valores + ['codigo_patrimonial' => (string) random_int(100000000000, 999999999999)]);
    }

    public function test_un_activo_creado_sin_codigo_recibe_ti_y_su_id(): void
    {
        $activo = $this->crearActivo();

        $esperado = 'TI-' . str_pad((string) $activo->id_activo, 6, '0', STR_PAD_LEFT);
        $this->assertSame($esperado, $activo->codigo_interno);
        $this->assertSame($esperado, DB::table('activo')->where('id_activo', $activo->id_activo)->value('codigo_interno'));
    }

    public function test_un_codigo_dado_no_se_pisa(): void
    {
        $this->assertSame('001', $this->crearActivo(['codigo_interno' => '001'])->codigo_interno);
    }

    public function test_si_el_codigo_ya_lo_tiene_otro_activo_se_agrega_un_sufijo(): void
    {
        $activo = $this->crearActivo(['codigo_interno' => 'PROVISIONAL']);
        $base = 'TI-' . str_pad((string) $activo->id_activo, 6, '0', STR_PAD_LEFT);

        // Otro activo tiene, escrito a mano, el código que le tocaría.
        $this->crearActivo(['codigo_interno' => $base]);
        $this->assertSame("{$base}-2", Activo::codigoInternoDisponible($activo->id_activo));

        $this->crearActivo(['codigo_interno' => "{$base}-2"]);
        $this->assertSame("{$base}-3", Activo::codigoInternoDisponible($activo->id_activo));
    }

    public function test_siga_sync_crea_los_activos_con_codigo_interno(): void
    {
        $this->crearCatalogosSiga();
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->assertMatchesRegularExpression('/^TI-\d{6}$/', $this->activoSiga($fila)->codigo_interno);
    }

    public function test_la_migracion_rellena_solo_los_vacios(): void
    {
        $sinCodigo = $this->crearActivo();
        $vacio = $this->crearActivo();
        $conCodigo = $this->crearActivo(['codigo_interno' => '001']);
        DB::table('activo')->where('id_activo', $sinCodigo->id_activo)->update(['codigo_interno' => null]);
        DB::table('activo')->where('id_activo', $vacio->id_activo)->update(['codigo_interno' => '']);

        $migracion = require database_path('migrations/2026_11_30_000005_rellenar_codigo_interno_de_activos.php');
        $migracion->up();

        $codigo = fn (Activo $a) => DB::table('activo')->where('id_activo', $a->id_activo)->value('codigo_interno');
        $this->assertSame(Activo::codigoInternoDisponible($sinCodigo->id_activo), $codigo($sinCodigo));
        $this->assertSame(Activo::codigoInternoDisponible($vacio->id_activo), $codigo($vacio));
        $this->assertSame('001', $codigo($conCodigo));
    }
}
