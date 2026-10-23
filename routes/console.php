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
// tabla espejo y, solo si salió bien, siga:sync la concilia con GAPTI. De
// noche para no competir con el uso real de SIGA. Si en producción la tabla
// la llena un proceso del lado de SIGA, se quita --extraer.
$sigaSync = Schedule::command('siga:sync --extraer')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->onOneServer();

if ($alertaSiga = config('services.siga.alert_email')) {
    $sigaSync->emailOutputOnFailure($alertaSiga);
}
