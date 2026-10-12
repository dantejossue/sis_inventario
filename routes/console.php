<?php

use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    /** @var ClosureCommand $this */
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sincronización SIGA -> GAPTI. Requiere `php artisan schedule:run` cada minuto
// en el cron del servidor. Horario nocturno: el query consolidado recorre toda
// SIG_PATRIMONIO y de día compite con el uso real de SIGA.
$sigaSync = Schedule::command('siga:sync')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->onOneServer();

if ($alertaSiga = config('services.siga.alert_email')) {
    $sigaSync->emailOutputOnFailure($alertaSiga);
}
