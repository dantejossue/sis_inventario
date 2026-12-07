<?php

namespace Tests\Feature\Ocs;

use App\Models\Activo;
use App\Models\OcsEquipo;
use App\Services\Ocs\FuenteOcs;
use App\Services\Ocs\InventarioOcs;
use App\Services\Ocs\OcsApi;
use App\Services\Ocs\OcsSincronizador;
use App\Support\FichaTecnica\FichaTecnica;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * Integración OCS Inventory → ficha técnica: vínculo por código patrimonial
 * con control de serie, sugerencia por serie, decisiones manuales que se
 * respetan, campos de OCS bloqueados y componentes.
 */
class OcsSincronizacionTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private FuenteFalsa $fuente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->actingAs($this->usuarioConRol('OPERADOR'));
        $this->fuente = new FuenteFalsa();
        $this->app->instance(OcsSincronizador::class, new OcsSincronizador($this->fuente));
    }

    private function sync(): OcsSincronizador
    {
        return new OcsSincronizador($this->fuente);
    }

    private function registrarActivo(string $codigo, string $serie, string $categoria = 'CPU'): Activo
    {
        $this->post(route('activos.store'), [
            'id_categoria' => $this->idCategoria($categoria),
            'id_marca' => $this->idMarca('HP'),
            'condicion_actual' => 'NUEVO',
            'codigo_patrimonial' => $codigo,
            'numero_serie' => $serie,
            'id_responsable_actual' => $this->idColaborador,
            'id_ubicacion_actual' => $this->idUbicacionA,
        ])->assertSessionHasNoErrors();

        return Activo::where('codigo_patrimonial', $codigo)->sole();
    }

    /** Inventario como lo devuelve una FuenteOcs (columnas como en la base de OCS). */
    private function inventario(int $id, ?string $codigo, string $serie, array $cambios = []): array
    {
        return array_replace_recursive([
            'hardware' => [
                'ID' => $id, 'DEVICEID' => "PC{$id}-2026", 'NAME' => "LAB-PC{$id}", 'WORKGROUP' => 'UNDC',
                'OSNAME' => 'Microsoft Windows 11 Pro', 'OSVERSION' => '10.0.22631', 'ARCH' => '64-bit',
                'PROCESSORT' => 'Intel(R) Core(TM) i5-8500T CPU @ 2.10GHz', 'MEMORY' => 16000,
                'IPADDR' => '10.10.20.41', 'USERID' => 'jperez',
                'LASTDATE' => '2026-12-07 10:00:00', 'LASTCOME' => '2026-12-07 10:05:00',
            ],
            'tablas' => [
                'accountinfo' => [['HARDWARE_ID' => $id, 'TAG' => '01715-2025', 'fields_3' => $codigo]],
                'bios' => [['HARDWARE_ID' => $id, 'SMANUFACTURER' => 'HP', 'SMODEL' => 'ProDesk 400 G4', 'SSN' => $serie,
                    'MMANUFACTURER' => 'HP', 'MMODEL' => '83F2']],
                'memories' => [
                    ['CAPTION' => 'DIMM 1', 'CAPACITY' => 8192, 'TYPE' => 'DDR4', 'SPEED' => '2666', 'SERIALNUMBER' => 'M1'],
                    ['CAPTION' => 'DIMM 2', 'CAPACITY' => 8192, 'TYPE' => 'DDR4', 'SPEED' => '2666', 'SERIALNUMBER' => 'M2'],
                ],
                'storages' => [
                    ['NAME' => 'Samsung SSD 870 EVO', 'MODEL' => '//./PHYSICALDRIVE0', 'DESCRIPTION' => 'Disk drive',
                        'TYPE' => 'Fixed hard disk media', 'DISKSIZE' => 244198, 'SERIALNUMBER' => 'S1', 'FIRMWARE' => 'SVT01'],
                ],
                'networks' => [
                    ['DESCRIPTION' => 'Intel Ethernet I219-LM', 'TYPE' => 'Ethernet', 'MACADDR' => 'a4:5d:36:7c:10:2e',
                        'IPADDRESS' => '10.10.20.41', 'STATUS' => 'Up', 'VIRTUALDEV' => 0],
                    ['DESCRIPTION' => 'Intel Ethernet I219-LM-QoS Packet Scheduler-0000', 'TYPE' => 'Ethernet',
                        'MACADDR' => 'a4:5d:36:7c:10:2e', 'STATUS' => 'Up', 'VIRTUALDEV' => 0],
                    ['DESCRIPTION' => 'VirtualBox Host-Only Ethernet Adapter', 'TYPE' => 'Ethernet',
                        'MACADDR' => '0a:00:27:00:00:0b', 'IPADDRESS' => '169.254.1.1', 'STATUS' => 'Up', 'VIRTUALDEV' => 0],
                ],
                'inputs' => [
                    ['TYPE' => 'Keyboard', 'CAPTION' => 'Teclado HID'],
                    ['TYPE' => 'Keyboard', 'CAPTION' => 'Teclado HID'],
                ],
                'printers' => [['NAME' => 'Microsoft Print to PDF', 'DRIVER' => 'Microsoft Print To PDF']],
            ],
            'software' => [['NAME' => 'Google Chrome', 'PUBLISHER' => 'Google LLC', 'VERSION' => '131']],
        ], $cambios);
    }

    public function test_interpreta_el_inventario_de_ocs(): void
    {
        $i = InventarioOcs::desde($this->inventario(5, '740899500001', 'MXL123'));

        $this->assertSame([
            'procesador' => 'Intel Core i5-8500T @ 2.10GHz',
            'memoria_ram' => '16 GB DDR4',
            'almacenamiento' => '256 GB',
            'tipo_almacenamiento' => 'SSD',
            'sistema_operativo' => 'Windows 11 Pro',
            'version_sistema_operativo' => '10.0.22631',
            'arquitectura' => '64 bits',
            'nombre_equipo' => 'LAB-PC5',
            'direccion_ip' => '10.10.20.41',
            'direccion_mac' => 'A4:5D:36:7C:10:2E',
            'dominio' => 'UNDC',
            'conexion_red' => 'CABLEADA',
        ], $i->ficha());

        $componentes = collect($i->componentes());
        $this->assertCount(2, $componentes->where('tipo', 'MEMORIA'));
        $this->assertSame('Samsung SSD 870 EVO', $componentes->firstWhere('tipo', 'DISCO')['datos']['Modelo']);
        // Sin filtros de Windows ni adaptadores virtuales; repetidos agrupados; sin impresoras virtuales.
        $this->assertCount(1, $componentes->where('tipo', 'RED'));
        $this->assertSame('2', $componentes->firstWhere('tipo', 'ENTRADA')['datos']['Cantidad']);
        $this->assertNull($componentes->firstWhere('tipo', 'IMPRESORA'));
    }

    public function test_vincula_por_codigo_patrimonial_y_llena_la_ficha(): void
    {
        $activo = $this->registrarActivo('740899500001', 'MXL-123');
        $this->fuente->equipos[5] = $this->inventario(5, ' 740899500001 ', 'MXL123.');

        $r = $this->sync()->ejecutar();

        $this->assertSame('COMPLETADO', $r->estado);
        $this->assertSame(1, $r->total_vinculados);

        $equipo = OcsEquipo::where('ocs_id', 5)->sole();
        $this->assertSame('VINCULADO', $equipo->estado);
        $this->assertSame('CODIGO_PATRIMONIAL', $equipo->vinculado_por);
        $this->assertSame($activo->id_activo, $equipo->id_activo);

        $tecnico = $activo->fresh()->activoTecnico;
        $this->assertSame('Intel Core i5-8500T @ 2.10GHz', $tecnico->procesador);
        $this->assertSame('CABLEADA', $tecnico->atributos['conexion_red']);
        $this->assertSame('5', (string) $tecnico->ocs_id);
        $this->assertSame('MXL123.', $tecnico->serial_bios);
        $this->assertTrue($tecnico->esDeOcs('procesador'));
        $this->assertFalse($tecnico->esDeOcs('antivirus'));
        $this->assertSame(2, DB::table('tecnico_componentes')->where('id_activo', $activo->id_activo)->where('tipo', 'MEMORIA')->count());

        // Queda en el historial como cambio de OCS; repetir sin cambios no agrega nada.
        $this->assertSame(1, DB::table('auditoria_cambios')->where('entidad_tipo', FichaTecnica::ENTIDAD_AUDITORIA)
            ->where('motivo', OcsSincronizador::MOTIVO_AUDITORIA)->count());
        $otra = $this->sync()->ejecutar(null, true);
        $this->assertSame(0, $otra->total_actualizados);
        $this->assertSame(1, DB::table('auditoria_cambios')->where('entidad_tipo', FichaTecnica::ENTIDAD_AUDITORIA)->count());

        // OCS no toca ubicación, responsable ni situación.
        $despues = $activo->fresh();
        $this->assertSame($activo->id_ubicacion_actual, $despues->id_ubicacion_actual);
        $this->assertSame($activo->id_responsable_actual, $despues->id_responsable_actual);
        $this->assertSame($activo->situacion_actual, $despues->situacion_actual);
    }

    public function test_serie_distinta_no_vincula_y_queda_para_revisar(): void
    {
        $activo = $this->registrarActivo('740899500001', 'MXL123');
        $this->fuente->equipos[5] = $this->inventario(5, '740899500001', 'OTRA999');

        $this->sync()->ejecutar();

        $equipo = OcsEquipo::where('ocs_id', 5)->sole();
        $this->assertSame('SERIE_DISTINTA', $equipo->estado);
        $this->assertNull($equipo->id_activo);
        $this->assertSame($activo->id_activo, $equipo->id_activo_sugerido);
        $this->assertNull($activo->fresh()->activoTecnico?->procesador);
    }

    public function test_sin_codigo_sugiere_el_activo_con_la_misma_serie(): void
    {
        $activo = $this->registrarActivo('740899500001', 'MXL123');
        $this->fuente->equipos[7] = $this->inventario(7, null, 'mxl-123');

        $this->sync()->ejecutar();

        $equipo = OcsEquipo::where('ocs_id', 7)->sole();
        $this->assertSame('SIN_VINCULAR', $equipo->estado);
        $this->assertSame($activo->id_activo, $equipo->id_activo_sugerido);
        $this->assertStringContainsString('Sin código patrimonial', $equipo->motivo);
    }

    public function test_las_decisiones_manuales_se_respetan_en_la_siguiente_sincronizacion(): void
    {
        $activo = $this->registrarActivo('740899500001', 'MXL123');
        $this->fuente->equipos[7] = $this->inventario(7, null, 'SIN-RELACION');
        $this->sync()->ejecutar();
        $equipo = OcsEquipo::where('ocs_id', 7)->sole();

        $this->post(route('ocs.equipos.vincular', $equipo->id_ocs_equipo), ['id_activo' => $activo->id_activo])
            ->assertSessionHas('success');
        $this->assertSame('VINCULADO', $equipo->fresh()->estado);
        $this->assertNotNull($activo->fresh()->activoTecnico->procesador);

        $this->sync()->ejecutar(null, true);
        $this->assertSame($activo->id_activo, $equipo->fresh()->id_activo);

        // Desvincular: la ficha conserva los datos pero vuelven a ser editables.
        $this->post(route('ocs.equipos.desvincular', $equipo->id_ocs_equipo))->assertSessionHas('success');
        $tecnico = $activo->fresh()->activoTecnico;
        $this->assertNotNull($tecnico->procesador);
        $this->assertFalse($tecnico->esDeOcs('procesador'));
        $this->assertSame(0, DB::table('tecnico_componentes')->where('id_activo', $activo->id_activo)->count());
        $this->sync()->ejecutar(null, true);
        $this->assertSame('SIN_VINCULAR', $equipo->fresh()->estado);

        $this->post(route('ocs.equipos.ignorar', $equipo->id_ocs_equipo));
        $this->sync()->ejecutar(null, true);
        $this->assertSame('IGNORADO', $equipo->fresh()->estado);
    }

    public function test_los_campos_de_ocs_no_se_editan_a_mano(): void
    {
        $activo = $this->registrarActivo('740899500001', 'MXL123');
        $this->fuente->equipos[5] = $this->inventario(5, '740899500001', 'MXL123');
        $this->sync()->ejecutar();

        $this->put(route('activos.ficha-tecnica.update', [$activo->id_activo, 'sistema']), [
            'sistema_operativo' => 'Linux',
            'antivirus' => 'ESET',
        ])->assertSessionHas('ficha_ok');

        $tecnico = $activo->fresh()->activoTecnico;
        $this->assertSame('Windows 11 Pro', $tecnico->sistema_operativo);
        $this->assertSame('ESET', $tecnico->antivirus);

        $this->get(route('activos.ver', $activo->id_activo))
            ->assertOk()
            ->assertSee('Datos de OCS Inventory')
            ->assertSee('Componentes')
            ->assertSee('Samsung SSD 870 EVO');
    }

    public function test_un_codigo_ya_vinculado_no_se_vincula_dos_veces(): void
    {
        $this->registrarActivo('740899500001', 'MXL123');
        $this->fuente->equipos[5] = $this->inventario(5, '740899500001', 'MXL123');
        $this->fuente->equipos[6] = $this->inventario(6, '740899500001', 'MXL123');

        $this->sync()->ejecutar();

        $this->assertSame('VINCULADO', OcsEquipo::where('ocs_id', 5)->value('estado'));
        $segundo = OcsEquipo::where('ocs_id', 6)->sole();
        $this->assertSame('SIN_VINCULAR', $segundo->estado);
        $this->assertStringContainsString('ya está vinculado', $segundo->motivo);
    }

    public function test_la_bandeja_lista_los_equipos_por_revisar(): void
    {
        $this->fuente->equipos[7] = $this->inventario(7, null, 'XYZ');
        $this->sync()->ejecutar();

        $this->get(route('ocs.equipos.index'))
            ->assertOk()
            ->assertSee('LAB-PC7')
            ->assertSee('Sin código patrimonial en OCS.');
    }

    public function test_la_api_de_ocs_se_lee_con_el_formato_oficial(): void
    {
        Http::fake([
            'ocs.test/ocsapi/v1/computers/listID' => Http::response([['ID' => 5]]),
            'ocs.test/ocsapi/v1/computers/lastupdate/*' => Http::response([['ID' => 5]]),
            'ocs.test/ocsapi/v1/computer/5' => Http::response(['5' => [
                'hardware' => ['ID' => 5, 'NAME' => 'LAB-PC5'],
                'bios' => [['SSN' => 'MXL123']],
                'accountinfo' => [['TAG' => 'x', 'fields_3' => '740899500001']],
                '' => [['NAME' => 'Google Chrome']],
            ]]),
        ]);

        $api = new OcsApi('https://ocs.test/ocsapi', 'gapti', 'secreto');

        $this->assertSame([5], $api->idsDesde(null));
        $this->assertSame([5], $api->idsDesde(1765000000));
        $equipo = $api->equipo(5);
        $this->assertSame('LAB-PC5', $equipo['hardware']['NAME']);
        $this->assertSame('MXL123', $equipo['tablas']['bios'][0]['SSN']);
        $this->assertSame('Google Chrome', $equipo['software'][0]['NAME']);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Basic ' . base64_encode('gapti:secreto')));
    }
}

/** Fuente en memoria: ocs_id => inventario. */
class FuenteFalsa implements FuenteOcs
{
    public array $equipos = [];

    public function idsDesde(?int $desdeUnix): array
    {
        return array_keys($this->equipos);
    }

    public function equipo(int $ocsId): ?array
    {
        return $this->equipos[$ocsId] ?? null;
    }

    public function nombre(): string
    {
        return 'Fuente de prueba';
    }
}
