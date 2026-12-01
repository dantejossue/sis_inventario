<?php

namespace Tests\Feature\Catalogos;

use App\Models\Activo;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Fase 2: la marca es un dato propio del activo y el modelo, opcional, debe
 * ser de esa marca (migración 2026_12_01_000001_separar_marca_de_modelo).
 */
class MarcaDelActivoTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private int $idHp;

    private int $idLenovo;

    private int $idProdesk;

    private int $idThinkcentre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();

        $this->idHp = $this->idMarca('HP');
        $this->idLenovo = $this->idMarca('LENOVO');
        $this->idProdesk = (int) DB::table('modelo')->where('nombre', 'PRODESK 400')->value('id_modelo');
        $this->idThinkcentre = DB::table('modelo')->insertGetId(['id_marca' => $this->idLenovo, 'nombre' => 'THINKCENTRE M70']);
    }

    private function nuevoActivo(array $valores): Activo
    {
        return Activo::create($valores + [
            'id_categoria' => $this->idCategoria('CPU'),
            'codigo_patrimonial' => sprintf('7408%08d', random_int(1, 99999999)),
            'condicion_actual' => 'BUENO',
            'situacion_actual' => 'DISPONIBLE',
        ]);
    }

    public function test_un_activo_puede_tener_marca_sin_modelo(): void
    {
        $activo = $this->nuevoActivo(['id_marca' => $this->idHp]);

        $this->assertSame($this->idHp, $activo->refresh()->id_marca);
        $this->assertNull($activo->id_modelo);
        $this->assertSame('HP', $activo->marcaModelo());
    }

    public function test_con_modelo_y_sin_marca_toma_la_marca_del_modelo(): void
    {
        $activo = $this->nuevoActivo(['id_modelo' => $this->idProdesk]);

        $this->assertSame($this->idHp, $activo->refresh()->id_marca);
        $this->assertSame('HP PRODESK 400', $activo->marcaModelo());
    }

    public function test_si_solo_cambia_el_modelo_la_marca_lo_sigue(): void
    {
        $activo = $this->nuevoActivo(['id_modelo' => $this->idProdesk]);

        $activo->update(['id_modelo' => $this->idThinkcentre]);

        $this->assertSame($this->idLenovo, $activo->refresh()->id_marca);
    }

    public function test_la_base_rechaza_un_modelo_de_otra_marca(): void
    {
        $this->expectException(QueryException::class);

        $this->nuevoActivo(['id_marca' => $this->idHp, 'id_modelo' => $this->idThinkcentre]);
    }

    public function test_la_base_rechaza_un_modelo_sin_marca(): void
    {
        $this->expectException(QueryException::class);

        // Directo a la tabla, sin el modelo Eloquent que completaría la marca.
        DB::table('activo')->insert([
            'id_modelo' => $this->idProdesk,
            'id_marca' => null,
            'codigo_patrimonial' => '740800000001',
        ]);
    }

    public function test_no_se_puede_borrar_un_modelo_en_uso(): void
    {
        $this->nuevoActivo(['id_modelo' => $this->idProdesk]);

        $this->expectException(QueryException::class);

        DB::table('modelo')->where('id_modelo', $this->idProdesk)->delete();
    }

    public function test_no_se_puede_cambiar_la_marca_de_un_modelo_en_uso(): void
    {
        $this->nuevoActivo(['id_modelo' => $this->idProdesk]);

        $this->expectException(QueryException::class);

        DB::table('modelo')->where('id_modelo', $this->idProdesk)->update(['id_marca' => $this->idLenovo]);
    }

    public function test_el_nombre_del_modelo_es_unico_por_marca_aunque_cambie_la_categoria(): void
    {
        $this->expectException(QueryException::class);

        DB::table('modelo')->insert([
            'id_marca' => $this->idHp,
            'id_categoria' => $this->idCategoria('Laptop'),
            'nombre' => 'PRODESK 400',
        ]);
    }

    public function test_un_codigo_siga_no_se_repite(): void
    {
        $this->nuevoActivo(['id_marca' => $this->idHp, 'codigo_siga' => '1372-1-1']);
        // Varios activos sin codigo_siga sí se permiten.
        $this->nuevoActivo(['id_marca' => $this->idHp]);
        $this->nuevoActivo(['id_marca' => $this->idHp]);

        $this->expectException(QueryException::class);

        $this->nuevoActivo(['id_marca' => $this->idHp, 'codigo_siga' => '1372-1-1']);
    }

    public function test_la_categoria_es_la_del_activo_aunque_el_modelo_sugiera_otra(): void
    {
        DB::table('modelo')->where('id_modelo', $this->idProdesk)->update(['id_categoria' => $this->idCategoria('Laptop')]);

        $activo = $this->nuevoActivo(['id_modelo' => $this->idProdesk, 'id_categoria' => $this->idCategoria('CPU')]);

        $this->assertSame('CPU', $activo->refresh()->categoriaEfectiva()->nombre);
    }
}
