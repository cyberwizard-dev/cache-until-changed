<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cache_until_changed_versions') || Schema::hasColumn('cache_until_changed_versions', 'scope_key')) {
            return;
        }

        Schema::table('cache_until_changed_versions', function (Blueprint $table): void {
            $table->string('scope_key', 512)->default('*');
            $table->dropPrimary(['table_name']);
            $table->primary(['table_name', 'scope_key']);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('cache_until_changed_versions') || ! Schema::hasColumn('cache_until_changed_versions', 'scope_key')) {
            return;
        }

        DB::table('cache_until_changed_versions')->where('scope_key', '<>', '*')->delete();

        Schema::table('cache_until_changed_versions', function (Blueprint $table): void {
            $table->dropPrimary(['table_name', 'scope_key']);
            $table->dropColumn('scope_key');
            $table->primary('table_name');
        });
    }
};
