<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Candado: RefreshDatabase borra y recrea la BD. Si por un config:cache o
     * una variable de entorno la conexión no apunta a una BD de pruebas, se
     * aborta antes de que ningún test toque datos reales (p. ej. gapti).
     *
     * Va aquí y no en setUp(): los traits (RefreshDatabase) corren dentro de
     * parent::setUp(), justo después de crear la aplicación.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $config = $app['config'];
        $bd = (string) $config->get('database.connections.' . $config->get('database.default') . '.database');

        if (! str_ends_with($bd, '_test')) {
            throw new RuntimeException(
                "Las pruebas deben correr sobre una BD *_test y la conexión apunta a '{$bd}'. "
                . 'Revisa phpunit.xml y ejecuta php artisan config:clear.'
            );
        }

        return $app;
    }
}
