<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BaseDatosPruebasTest extends TestCase
{
    use RefreshDatabase;

    public function test_las_pruebas_corren_sobre_gapti_test(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('gapti_test', DB::connection()->getDatabaseName());
    }

    public function test_las_migraciones_corren_completas_en_la_bd_de_pruebas(): void
    {
        $migracionesEnDisco = count(glob(database_path('migrations/*.php')));

        $this->assertSame($migracionesEnDisco, DB::table('migrations')->count());
        $this->assertTrue(Schema::hasTable('activo'));
        $this->assertTrue(Schema::hasTable('siga_patrimonio_ti'));
    }

    public function test_la_conexion_siga_no_apunta_al_siga_real(): void
    {
        $this->assertSame('siga_no_usar_en_tests', config('database.connections.siga.database'));
        $this->assertEmpty(config('services.siga.alert_email'));
    }
}
