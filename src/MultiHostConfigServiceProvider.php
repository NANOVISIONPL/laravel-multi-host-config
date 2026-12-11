<?php

namespace Nanovision\MultiHostConfig;

use Illuminate\Support\ServiceProvider;

final class MultiHostConfigServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/laravel-multi-host-config.php' => config_path('laravel-multi-host-config.php'),
        ], 'laravel-multi-host-config');
    }
}