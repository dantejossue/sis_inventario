<?php

use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    /** @var ClosureCommand $this */
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Integración SIGA -> GAPTI en dos pasos. Requiere `php artisan schedule:run`
// cada minuto en el cron del servidor.
// 1) siga:extraer copia los bienes TI de SIGA a la tabla espejo (~2 s). De
//    noche para no competir con el uso real de SIGA. Si en producción la
//    tabla la llena un proceso del lado de SIGA, se quita esta tarea.
// 2) siga:sync concilia la copia con GAPTI. Si la extracción falló, trabaja
//    sobre la copia anterior (no encuentra cambios nuevos).
$sigaExtraer = Schedule::command('siga:extraer')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->onOneServer();

$sigaSync = Schedule::command('siga:sync')
    ->dailyAt('02:10')
    ->withoutOverlapping()
    ->onOneServer();

if ($alertaSiga = config('services.siga.alert_email')) {
    $sigaExtraer->emailOutputOnFailure($alertaSiga);
    $sigaSync->emailOutputOnFailure($alertaSiga);
}
