<?php

namespace Cyberwizard\CacheUntilChanged\Tests;

use Cyberwizard\CacheUntilChanged\CacheUntilChangedServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [CacheUntilChangedServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('people', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('memberships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('team_id');
            $table->unsignedInteger('person_id');
            $table->timestamps();
        });

        Schema::create('visits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('team_id');
            $table->string('tenant_code')->nullable();
            $table->timestamp('changed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cache_until_changed_versions', function (Blueprint $table): void {
            $table->string('table_name', 190);
            $table->string('scope_key', 512)->default('*');
            $table->unsignedBigInteger('version')->default(0);
            $table->timestamp('changed_at', 6)->nullable();
            $table->primary(['table_name', 'scope_key']);
        });
    }
}
