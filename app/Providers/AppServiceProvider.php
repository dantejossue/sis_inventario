<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Integración OCS: la fuente (API o base) sale de config/services.php.
        $this->app->bind(\App\Services\Ocs\OcsSincronizador::class, fn () => \App\Services\Ocs\OcsSincronizador::desdeConfig());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}