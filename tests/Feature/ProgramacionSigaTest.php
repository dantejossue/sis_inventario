<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class ProgramacionSigaTest extends TestCase
{
    private function eventoSigaSync(): Event
    {
        $eventos = collect(app(Schedule::class)->events())
            ->filter(fn (Event $e) => str_contains((string) $e->command, 'siga:sync --extraer'));

        $this->assertCount(1, $eventos, 'Debe haber exactamente una tarea siga:sync --extraer programada.');

        return $eventos->first();
    }

    public function test_siga_sync_extrae_y_concilia_a_las_2_y_a_las_13(): void
    {
        $this->assertSame('0 2,13 * * *', $this->eventoSigaSync()->expression);
    }

    public function test_siga_sync_no_se_superpone_ni_corre_en_dos_servidores(): void
    {
        $evento = $this->eventoSigaSync();

        $this->assertTrue($evento->withoutOverlapping);
        $this->assertTrue($evento->onOneServer);
    }
}
