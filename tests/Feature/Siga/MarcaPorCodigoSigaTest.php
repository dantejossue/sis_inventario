<?php

namespace Tests\Feature\Siga;

use App\Models\Activo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * F2 de catálogos curados: la marca de un bien del SIGA sale de su código de
 * marca (siga_marca), no de su nombre.
 */
class MarcaPorCodigoSigaTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private const MIGRACION = 'database/migrations/2026_12_06_000002_create_siga_marca_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
    }

    private function activoDeSiga(array $valores): Activo
    {
        $fila = $this->filaEspejo($valores);
        DB::table('siga_patrimonio_ti')->insert($fila);
        $this->sincronizar();

        return $this->activoSiga($fila);
    }

    private function idDeCodigo(string $codigo): ?int
    {
        $id = DB::table('siga_marca')->where('codigo_marca', $codigo)->value('id_marca');

        return $id === null ? null : (int) $id;
    }

    public function test_la_migracion_carga_los_151_codigos_aprobados(): void
    {
        $this->assertSame(151, DB::table('siga_marca')->count());
        $this->assertSame(['1-1307', '1-328'], DB::table('siga_marca')->where('sin_dato', true)->orderBy('codigo_marca')->pluck('codigo_marca')->all());
        $this->assertSame(0, DB::table('siga_marca')->where('sin_dato', false)->whereNull('id_marca')->count());

        // D LINK (1-691) y D-LINK apuntan a la misma marca; KEYBOARD (1-474) a VASTEC.
        $this->assertSame($this->idMarca('D-LINK'), $this->idDeCodigo('1-691'));
        $this->assertSame($this->idMarca('VASTEC'), $this->idDeCodigo('1-474'));
        $this->assertSame($this->idMarca('PEAVEY'), $this->idDeCodigo('1-1294'));
        $this->assertFalse(DB::table('marca')->whereIn('nombre', ['D LINK', 'PEAVY', 'KONIKA MINOLTA'])->exists());
    }

    public function test_une_las_marcas_duplicadas_con_sus_modelos_y_activos(): void
    {
        // Como en gapti antes de F2: "D LINK" y "D-LINK" eran dos marcas.
        $dLink = $this->idMarca('D-LINK');
        $duplicada = DB::table('marca')->insertGetId(['nombre' => 'D LINK']);
        $comun = DB::table('modelo')->insertGetId(['id_marca' => $dLink, 'nombre' => 'DES-1024D']);
        $repetido = DB::table('modelo')->insertGetId(['id_marca' => $duplicada, 'nombre' => 'des-1024d']);
        $propio = DB::table('modelo')->insertGetId(['id_marca' => $duplicada, 'nombre' => 'DIR-615']);
        $conModeloRepetido = $this->activoDeSiga(['marca_nombre' => 'D LINK', 'modelo' => null]);
        $conModeloPropio = $this->activoDeSiga(['marca_nombre' => 'D LINK', 'modelo' => null]);
        DB::table('activo')->where('id_activo', $conModeloRepetido->id_activo)->update(['id_marca' => $duplicada, 'id_modelo' => $repetido]);
        DB::table('activo')->where('id_activo', $conModeloPropio->id_activo)->update(['id_marca' => $duplicada, 'id_modelo' => $propio]);
        DB::table('siga_pendientes')->insert(['tipo' => 'MODELO', 'valor_origen' => 'DGS-1100', 'contexto' => (string) $duplicada, 'estado' => 'PENDIENTE']);

        $this->artisan('migrate:refresh', ['--path' => self::MIGRACION])->assertSuccessful();

        $this->assertFalse(DB::table('marca')->where('id_marca', $duplicada)->exists());
        $this->assertFalse(DB::table('modelo')->where('id_modelo', $repetido)->exists());
        $this->assertSame([$dLink, $comun], [(int) $conModeloRepetido->refresh()->id_marca, (int) $conModeloRepetido->id_modelo]);
        $this->assertSame([$dLink, $propio], [(int) $conModeloPropio->refresh()->id_marca, (int) $conModeloPropio->id_modelo]);
        $this->assertSame($dLink, (int) DB::table('modelo')->where('id_modelo', $propio)->value('id_marca'));
        $this->assertSame((string) $dLink, DB::table('siga_pendientes')->where('valor_origen', 'DGS-1100')->value('contexto'));
        $this->assertSame($dLink, $this->idDeCodigo('1-691'));
    }

    public function test_la_marca_sale_del_codigo_aunque_cambie_el_nombre_en_el_siga_o_en_gapti(): void
    {
        DB::table('marca')->where('nombre', 'HP')->update(['nombre' => 'HEWLETT PACKARD']);
        $fila = $this->filaEspejo(['marca_nombre' => 'HP INC', 'tipo_marca' => '1', 'marca' => 1122]);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->assertSame($this->idDeCodigo('1-1122'), $this->activoSiga($fila)->id_marca);
        // El nombre nuevo del SIGA solo deja un aviso (F4); el enlace no cambia.
        $this->assertSame('HP INC', DB::table('siga_pendientes')->where('tipo', 'MARCA')->value('valor_origen'));
    }

    public function test_un_codigo_nuevo_queda_pendiente_y_al_resolverlo_se_enlaza(): void
    {
        $fila = $this->filaEspejo(['marca_nombre' => 'NUEVA MARCA', 'tipo_marca' => '1', 'marca' => 9999, 'modelo' => null]);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_marca);
        $pendiente = DB::table('siga_pendientes')->where('tipo', 'MARCA')->sole();
        $this->assertSame(['NUEVA MARCA', '1-9999'], [$pendiente->valor_origen, $pendiente->contexto]);

        $idHp = $this->idMarca('HP');
        $this->actingAs($this->usuarioConRol());
        $this->postJson(route('siga.pendientes.asociar', $pendiente->id_pendiente), ['id_destino' => $idHp])->assertOk();
        $this->assertSame($idHp, $this->idDeCodigo('1-9999'));

        $this->sincronizar();
        $this->assertSame($idHp, $activo->refresh()->id_marca);

        $this->postJson(route('siga.pendientes.reabrir', $pendiente->id_pendiente))->assertOk();
        $this->assertNull($this->idDeCodigo('1-9999'));
    }

    public function test_los_codigos_sin_marca_no_generan_pendiente(): void
    {
        $fila = $this->filaEspejo(['marca_nombre' => 'CUALQUIER TEXTO', 'tipo_marca' => '1', 'marca' => 328, 'modelo' => null]);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->assertNull($this->activoSiga($fila)->id_marca);
        $this->assertSame(0, DB::table('siga_pendientes')->where('tipo', 'MARCA')->count());
    }

    public function test_la_pantalla_de_marcas_muestra_sus_codigos_del_siga(): void
    {
        $this->actingAs($this->usuarioConRol())
            ->get(route('marcas.index'))
            ->assertOk()
            ->assertSee('1-1122')
            ->assertSee('WD ELEMENTS');
    }
}
