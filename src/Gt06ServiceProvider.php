<?php

namespace TrackAnyDevice\Gt06;

use Illuminate\Support\ServiceProvider;
use TrackAnyDevice\Gt06\Console\Commands\ConsumeGt06Stream;

class Gt06ServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/gt06.php', 'gt06');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/gt06.php' => config_path('gt06.php'),
            ], 'gt06-config');

            $this->commands([
                ConsumeGt06Stream::class,
            ]);
        }
    }
}
