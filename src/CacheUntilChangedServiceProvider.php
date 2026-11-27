<?php

namespace Cyberwizard\CacheUntilChanged;

use Cyberwizard\CacheUntilChanged\Console\Commands\InstallTriggersCommand;
use Illuminate\Support\ServiceProvider;

class CacheUntilChangedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cache-until-changed.php', 'cache-until-changed');

        $this->app->singleton(CacheUntilChanged::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/cache-until-changed.php' => config_path('cache-until-changed.php'),
            ], 'cache-until-changed-config');

            $this->publishes([
                __DIR__.'/../database/migrations/2026_11_27_000000_create_cache_until_changed_versions_table.php' => database_path('migrations/2026_11_27_000000_create_cache_until_changed_versions_table.php'),
                __DIR__.'/../database/migrations/2026_11_27_010000_add_scoped_versions.php' => database_path('migrations/2026_11_27_010000_add_scoped_versions.php'),
            ], 'cache-until-changed-migrations');

            $this->commands([InstallTriggersCommand::class]);
        }
    }
}
