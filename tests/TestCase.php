<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * RefreshDatabase wipes whichever database the app is connected to. A cached production
     * config (php artisan optimize, as used in load-test mode) ignores phpunit.xml and points
     * the tests at the real database, so refuse to start unless this is clearly a test setup.
     */
    protected function setUpTraits()
    {
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        if (! $this->app->environment('testing') || ! str_ends_with($database, '_test')) {
            throw new RuntimeException(sprintf(
                "Refusing to run the tests: environment is '%s' and the database is '%s' "
                . "(expected 'testing' and a name ending in _test). "
                . 'Run `php artisan optimize:clear` and make sure the load-test override is not active.',
                $this->app->environment(),
                $database,
            ));
        }

        return parent::setUpTraits();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
