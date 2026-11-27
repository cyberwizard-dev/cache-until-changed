<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cache_until_changed_versions', function (Blueprint $table): void {
            $table->string('table_name', 190)->primary();
            $table->unsignedBigInteger('version')->default(0);
            $table->timestamp('changed_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cache_until_changed_versions');
    }
};
