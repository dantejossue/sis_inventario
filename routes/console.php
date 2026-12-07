<?php

use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    /** @var ClosureCommand $this */
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Integración SIGA -> GAPTI. Requiere `php artisan schedule:run` cada minuto
// en el cron del servidor (Laravel decide qué tareas tocan a esa hora).
// Una sola tarea encadenada: siga:extraer copia los bienes TI de SIGA a la
// tabla espejo y, solo si salió bien, siga:sync la concilia con GAPTI. A las
// 02:00 y a las 13:00 (hora de almuerzo, poco uso de SIGA); la extracción
// tarda ~2 s. Si en producción la tabla la llena un proceso del lado de SIGA,
// se quita --extraer.
$sigaSync = Schedule::command('siga:sync --extraer')
    ->twiceDaily(2, 13)
    ->withoutOverlapping()
    ->onOneServer();

if ($alertaSiga = config('services.siga.alert_email')) {
    $sigaSync->emailOutputOnFailure($alertaSiga);
}

// Integración OCS Inventory -> ficha técnica: cada hora, solo los equipos con
// inventario nuevo. Se activa con OCS_SYNC_PROGRAMADO=true cuando la API de
// OCS ya responde desde el servidor de GAPTI.
if (config('services.ocs.sync_programado')) {
    Schedule::command('ocs:sync')->hourly()->withoutOverlapping()->onOneServer();
}
