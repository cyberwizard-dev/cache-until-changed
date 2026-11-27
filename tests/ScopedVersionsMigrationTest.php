<?php

namespace Cyberwizard\CacheUntilChanged\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ScopedVersionsMigrationTest extends TestCase
{
    public function test_it_upgrades_existing_global_version_rows_without_losing_them(): void
    {
        Schema::drop('cache_until_changed_versions');
        Schema::create('cache_until_changed_versions', function (Blueprint $table): void {
            $table->string('table_name', 190)->primary();
            $table->unsignedBigInteger('version')->default(0);
            $table->timestamp('changed_at', 6)->nullable();
        });

        DB::table('cache_until_changed_versions')->insert([
            'table_name' => 'visits',
            'version' => 12,
            'changed_at' => now(),
        ]);

        $migration = require __DIR__.'/../database/migrations/2026_11_27_010000_add_scoped_versions.php';
        $migration->up();

        $this->assertTrue(Schema::hasColumn('cache_until_changed_versions', 'scope_key'));
        $this->assertSame(12, (int) DB::table('cache_until_changed_versions')->where('table_name', 'visits')->where('scope_key', '*')->value('version'));

        DB::table('cache_until_changed_versions')->insert([
            'table_name' => 'visits',
            'scope_key' => '7:team_id1:1',
            'version' => 3,
            'changed_at' => now(),
        ]);

        $this->assertSame(2, DB::table('cache_until_changed_versions')->where('table_name', 'visits')->count());
    }
}
