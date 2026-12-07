<?php

namespace Tests\Feature\Siga;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenarioSiga;
use Tests\TestCase;

/**
 * La ubicación se resuelve por el código SIGA del ambiente, sin depender de la
 * sede del bien en SIGA (diagnóstico 2026-11-30, §3.5 alternativa 3a), y los
 * pendientes que dejan de aparecer se cierran solos.
 */
class UbicacionPorCodigoTest extends TestCase
{
    use EscenarioSiga;
    use RefreshDatabase;

    private int $idOtraSede;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearCatalogosSiga();
        $this->idOtraSede = $this->crearSede('OTRA SEDE', '7-547');
    }

    private function pendientesUbicacion(string $estado = 'PENDIENTE')
    {
        return DB::table('siga_pendientes')->where('tipo', 'UBICACION')->where('estado', $estado);
    }

    /** Desde la F4 la ubicación no genera pendientes: el ciclo de vida se prueba con un modelo desconocido. */
    private function pendientesModelo(string $estado = 'PENDIENTE')
    {
        return DB::table('siga_pendientes')->where('tipo', 'MODELO')->where('estado', $estado);
    }

    // --- Resolución ---------------------------------------------------------

    public function test_un_solo_candidato_se_resuelve_aunque_este_en_otra_sede(): void
    {
        $idLab = $this->crearUbicacion($this->idOtraSede, 'LABORATORIO', ['codigo_siga' => '125-103']);

        // SIGA dice SEDE 1, pero el ambiente solo existe en GAPTI colgado de la otra sede.
        $fila = $this->filaEspejo($this->ambiente('125-103', 'LABORATORIO') + ['sede' => 1]);
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $this->assertSame($idLab, $this->snapshotDe($this->activoSiga($fila))->id_ubicacion_siga);
        $this->assertSame(0, $this->pendientesUbicacion()->count());
    }

    public function test_con_varios_candidatos_se_queda_en_la_ubicacion_actual_del_activo(): void
    {
        // El mismo ambiente (100-1) duplicado en la otra sede.
        $idDuplicada = $this->crearUbicacion($this->idOtraSede, 'OFICINA A', ['codigo_siga' => '100-1']);

        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar(); // Activo nuevo, ambiguo: queda sin ubicación y con pendiente.

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_ubicacion_actual);

        // La OTI lo ubica a mano en la duplicada; SIGA sigue trayendo 100-1.
        $activo->update(['id_ubicacion_actual' => $idDuplicada]);
        $resultado = $this->sincronizar();

        $activo->refresh();
        $this->assertSame($idDuplicada, $activo->id_ubicacion_actual, 'No se mueve.');
        $this->assertSame($idDuplicada, $this->snapshotDe($activo)->id_ubicacion_siga);
        $this->assertNotSame('PENDIENTE_ACTUALIZACION', $activo->estado_siga);
        $this->assertSame(0, $resultado['activos_marcados_pendiente']);
    }

    public function test_un_activo_nuevo_con_codigo_ambiguo_queda_sin_ubicacion_siga_y_sin_pendiente(): void
    {
        $this->crearUbicacion($this->idOtraSede, 'OFICINA A', ['codigo_siga' => '100-1']);

        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_ubicacion_actual);
        $this->assertNull($this->snapshotDe($activo)->id_ubicacion_siga);
        $this->assertSame(0, DB::table('siga_pendientes')->where('tipo', 'UBICACION')->count());
    }

    public function test_sin_candidatos_no_genera_pendiente_y_un_alias_resuelto_antes_de_f4_se_sigue_aplicando(): void
    {
        $fila = $this->filaEspejo($this->ambiente('300-7', 'AMBIENTE NUEVO'));
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertNull($activo->id_ubicacion_actual);
        $this->assertSame(0, DB::table('siga_pendientes')->count());

        // Pendiente de ubicación resuelto antes de la F4: sigue sirviendo de alias.
        DB::table('siga_pendientes')->insert(['tipo' => 'UBICACION', 'valor_origen' => 'AMBIENTE NUEVO', 'contexto' => '300-7',
            'estado' => 'RESUELTO', 'id_destino_resuelto' => $this->idUbicacionB]);
        $this->sincronizar();

        $this->assertSame($this->idUbicacionB, $this->snapshotDe($activo)->id_ubicacion_siga);
        $this->assertNull($activo->refresh()->id_ubicacion_actual, 'Queda como referencia; el bien sigue por ubicar.');
        $this->assertSame(0, $this->pendientesUbicacion()->count());
    }

    public function test_si_solo_cambia_la_sede_en_siga_el_activo_no_se_mueve_y_la_sede_queda_como_referencia(): void
    {
        $fila = $this->filaEspejo();
        $this->cargarEspejo($fila);
        $this->sincronizar();

        $activo = $this->activoSiga($fila);
        $this->assertSame($this->idSedePrincipal, $this->snapshotDe($activo)->id_sede_siga);

        // Mismo ambiente, SIGA cambia la SEDE del bien.
        $this->cargarEspejo(['sede' => 7] + $fila);
        $resultado = $this->sincronizar();

        $activo->refresh();
        $this->assertSame($this->idUbicacionA, $this->snapshotDe($activo)->id_ubicacion_siga);
        $this->assertNotSame('PENDIENTE_ACTUALIZACION', $activo->estado_siga);
        $this->assertSame(0, $resultado['activos_marcados_pendiente']);
        $this->assertSame($this->idOtraSede, $this->snapshotDe($activo)->id_sede_siga);
        $this->assertSame(0, $this->pendientesUbicacion()->count());
    }

    // --- Cierre automático de pendientes ------------------------------------

    public function test_un_pendiente_que_ya_no_aparece_se_cierra_en_una_corrida_completa_sin_errores(): void
    {
        // Pendiente del formato antiguo (contexto = id_sede), como los 101 actuales.
        DB::table('siga_pendientes')->insert([
            'tipo' => 'UBICACION', 'valor_origen' => 'OFICINA A', 'contexto' => (string) $this->idSedePrincipal,
            'estado' => 'PENDIENTE', 'veces_visto' => 12,
        ]);

        $this->cargarEspejo($this->filaEspejo());
        $resultado = $this->sincronizar();

        $this->assertSame(1, $resultado['pendientes_cerrados']);
        $cerrado = DB::table('siga_pendientes')->sole();
        $this->assertSame('RESUELTO', $cerrado->estado);
        $this->assertNull($cerrado->id_destino_resuelto);
        $this->assertNull($cerrado->resuelto_por);
        $this->assertNotNull($cerrado->resuelto_en);
        $this->assertTrue(DB::table('auditoria_cambios')->where('entidad_tipo', 'SIGA_PENDIENTE')->where('entidad_id', $cerrado->id_pendiente)->exists());
    }

    public function test_si_hay_filas_con_error_no_se_cierra_ningun_pendiente(): void
    {
        DB::table('siga_pendientes')->insert([
            'tipo' => 'UBICACION', 'valor_origen' => 'OFICINA A', 'contexto' => (string) $this->idSedePrincipal,
            'estado' => 'PENDIENTE',
        ]);

        // Una fila sin código patrimonial no se puede crear: filas_con_error = 1.
        $this->cargarEspejo($this->filaEspejo(), $this->filaEspejo(['codigo_activo' => null]));
        $resultado = $this->sincronizar();

        $this->assertSame(1, $resultado['filas_con_error']);
        $this->assertSame(0, $resultado['pendientes_cerrados']);
        $this->assertSame(1, $this->pendientesUbicacion()->count());
    }

    public function test_un_pendiente_cerrado_que_reaparece_se_reabre(): void
    {
        $fila = $this->filaEspejo(['modelo' => 'MODELO DESCONOCIDO']);
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $this->assertSame(1, $this->pendientesModelo()->count());

        // El bien pasa a un modelo conocido: el pendiente deja de aparecer y se cierra.
        $this->cargarEspejo(['modelo' => 'PRODESK 400'] + $fila);
        $this->assertSame(1, $this->sincronizar()['pendientes_cerrados']);
        $this->assertSame(0, $this->pendientesModelo()->count());

        // Vuelve al modelo desconocido: se reabre el mismo registro.
        $this->cargarEspejo($fila);
        $this->sincronizar();
        $this->assertSame(1, $this->pendientesModelo()->count());
        $this->assertSame(1, DB::table('siga_pendientes')->count());
        $this->assertNull(DB::table('siga_pendientes')->value('resuelto_en'));
    }

    public function test_un_pendiente_ignorado_no_se_reabre_ni_se_cierra(): void
    {
        $fila = $this->filaEspejo(['modelo' => 'MODELO DESCONOCIDO']);
        $this->cargarEspejo($fila);
        $this->sincronizar();
        DB::table('siga_pendientes')->update(['estado' => 'IGNORADO']);

        $this->sincronizar();
        $this->assertSame('IGNORADO', DB::table('siga_pendientes')->value('estado'));

        $this->cargarEspejo($this->filaEspejo());
        $this->sincronizar();
        $this->assertSame('IGNORADO', DB::table('siga_pendientes')->value('estado'));
    }

    // --- Comando siga:codigos-ubicacion ------------------------------------

    public function test_el_comando_rellena_por_texto_y_lista_los_textos_con_dos_codigos(): void
    {
        DB::table('ubicaciones')->update(['codigo_siga' => null]);
        $idDuplicada = $this->crearUbicacion($this->idOtraSede, 'Oficina  á', []); // mismo texto normalizado que "OFICINA A"
        $idCni = $this->crearUbicacion($this->idSedePrincipal, 'SEDE CNI');
        $idSinMatch = $this->crearUbicacion($this->idSedePrincipal, 'AMBIENTE SIN BIENES');

        $this->cargarEspejo(
            $this->filaEspejo($this->ambiente('100-1', 'OFICINA A')),
            $this->filaEspejo($this->ambiente('100-2', 'OFICINA B')),
            $this->filaEspejo($this->ambiente('130-103', 'SEDE CNI')),
            $this->filaEspejo($this->ambiente('0-5', 'SEDE CNI')),
        );

        $this->artisan('siga:codigos-ubicacion')
            ->expectsOutputToContain('130-103 (1 bienes), 0-5 (1 bienes)')
            ->assertSuccessful();

        $codigo = fn (int $id) => DB::table('ubicaciones')->where('id_ubicacion', $id)->value('codigo_siga');
        $this->assertSame('100-1', $codigo($this->idUbicacionA));
        $this->assertSame('100-1', $codigo($idDuplicada));
        $this->assertSame('100-2', $codigo($this->idUbicacionB));
        $this->assertNull($codigo($idCni), 'Un texto con 2 códigos se resuelve a mano.');
        $this->assertNull($codigo($idSinMatch));
    }

    public function test_el_comando_no_sobrescribe_y_dry_run_no_escribe(): void
    {
        DB::table('ubicaciones')->where('id_ubicacion', $this->idUbicacionB)->update(['codigo_siga' => null]);
        DB::table('ubicaciones')->where('id_ubicacion', $this->idUbicacionA)->update(['codigo_siga' => '555-5']);
        $this->cargarEspejo(
            $this->filaEspejo($this->ambiente('100-1', 'OFICINA A')),
            $this->filaEspejo($this->ambiente('100-2', 'OFICINA B')),
        );

        $this->artisan('siga:codigos-ubicacion --dry-run')->assertSuccessful();
        $this->assertNull(DB::table('ubicaciones')->where('id_ubicacion', $this->idUbicacionB)->value('codigo_siga'));

        $this->artisan('siga:codigos-ubicacion')->assertSuccessful();
        $this->assertSame('555-5', DB::table('ubicaciones')->where('id_ubicacion', $this->idUbicacionA)->value('codigo_siga'));
        $this->assertSame('100-2', DB::table('ubicaciones')->where('id_ubicacion', $this->idUbicacionB)->value('codigo_siga'));
    }
}
