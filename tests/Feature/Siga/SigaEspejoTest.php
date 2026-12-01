<?php

namespace Tests\Feature\Siga;

use App\Services\Siga\SigaEspejo;
use App\Services\Siga\SigaEspejoRechazado;
use App\Services\Siga\SigaExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * SigaEspejo reemplaza el espejo solo con una copia válida, y siga:extraer
 * falla con el resumen cuando la copia se rechaza (diagnóstico 2026-11-30, §6).
 */
class SigaEspejoTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private function espejo(): SigaEspejo
    {
        return app(SigaEspejo::class);
    }

    /** @return list<array> */
    private function copia(int $filas): array
    {
        return array_map(fn () => $this->filaSigaCompleta(), range(1, $filas));
    }

    /** siga:extraer con un SigaExtractor que no se conecta a SIGA: devuelve $filas. */
    private function fingirSiga(array $filas): void
    {
        $this->app->bind(SigaExtractor::class, fn ($app) => new class($app->make(SigaEspejo::class), $filas) extends SigaExtractor
        {
            public function __construct(SigaEspejo $espejo, private array $filas)
            {
                parent::__construct($espejo);
            }

            protected function leer(): array
            {
                return array_map(fn ($f) => (object) $f, $this->filas);
            }
        });
    }

    public function test_una_copia_valida_reemplaza_el_espejo_y_borra_el_aviso(): void
    {
        Cache::forever(SigaEspejo::CACHE_ULTIMO_RECHAZO, ['fecha' => now()->toDateTimeString()]);

        $resultado = $this->espejo()->reemplazar($this->copia(3));

        $this->assertSame(3, $resultado['filas']);
        $this->assertSame(3, DB::table('siga_patrimonio_ti')->count());
        $this->assertNotNull(DB::table('siga_patrimonio_ti')->value('extraido_en'));
        $this->assertNull(Cache::get(SigaEspejo::CACHE_ULTIMO_RECHAZO));
    }

    public function test_una_copia_rechazada_deja_el_espejo_intacto_y_guarda_el_aviso(): void
    {
        $this->espejo()->reemplazar($this->copia(3));
        $antes = DB::table('siga_patrimonio_ti')->pluck('codigo_siga')->all();

        $mala = $this->copia(3);
        $mala[0]['codigo_activo'] = '123';

        try {
            $this->espejo()->reemplazar($mala);
            $this->fail('La copia debió rechazarse.');
        } catch (SigaEspejoRechazado $e) {
            $this->assertSame(['sbn_invalido'], $e->resultado->reglasFallidas());
        }

        $this->assertSame($antes, DB::table('siga_patrimonio_ti')->pluck('codigo_siga')->all());
        $aviso = Cache::get(SigaEspejo::CACHE_ULTIMO_RECHAZO);
        $this->assertSame(['sbn_invalido'], $aviso['reglas']);
        $this->assertStringContainsString('rechazada', $aviso['resumen']);
    }

    public function test_el_umbral_se_mide_contra_el_espejo_actual(): void
    {
        $this->espejo()->reemplazar($this->copia(20));

        $this->expectException(SigaEspejoRechazado::class);
        $this->espejo()->reemplazar($this->copia(18)); // 90 %
    }

    public function test_forzar_umbral_acepta_la_caida_y_lo_registra_en_el_log_con_las_filas(): void
    {
        $this->espejo()->reemplazar($this->copia(20));
        Log::spy();

        $resultado = $this->espejo()->reemplazar($this->copia(10), forzarUmbral: true);

        $this->assertTrue($resultado['umbral_forzado']);
        $this->assertSame(10, DB::table('siga_patrimonio_ti')->count());
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $m) => str_contains($m, '--forzar-umbral') && str_contains($m, 'copia de 10 filas frente a 20') && str_contains($m, '50 %'),
        )->once();
    }

    public function test_siga_extraer_falla_con_el_resumen_si_la_copia_se_rechaza(): void
    {
        $this->espejo()->reemplazar($this->copia(20));
        $this->fingirSiga($this->copia(10));

        $this->artisan('siga:extraer')
            ->expectsOutputToContain('Copia de SIGA rechazada')
            ->assertFailed();

        $this->assertSame(20, DB::table('siga_patrimonio_ti')->count());
    }

    public function test_siga_extraer_con_forzar_umbral_acepta_la_copia(): void
    {
        $this->espejo()->reemplazar($this->copia(20));
        $this->fingirSiga($this->copia(10));

        $this->artisan('siga:extraer --forzar-umbral')
            ->expectsOutputToContain('--forzar-umbral')
            ->assertSuccessful();

        $this->assertSame(10, DB::table('siga_patrimonio_ti')->count());
    }

    public function test_si_la_extraccion_falla_siga_sync_no_concilia(): void
    {
        $this->fingirSiga([]);

        $this->artisan('siga:sync --extraer')
            ->expectsOutputToContain('No se concilió porque la extracción de SIGA falló.')
            ->assertFailed();

        $this->assertSame(0, DB::table('siga_sync_logs')->count());
    }

    public function test_la_pantalla_de_pendientes_muestra_el_ultimo_rechazo(): void
    {
        $this->espejo()->reemplazar($this->copia(3));
        try {
            $this->espejo()->reemplazar([]);
        } catch (SigaEspejoRechazado) {
        }

        $this->actingAs($this->usuarioConRol('ADMINISTRADOR'))
            ->get(route('siga.pendientes.index'))
            ->assertOk()
            ->assertSee('se rechazó (vacia)');
    }
}
