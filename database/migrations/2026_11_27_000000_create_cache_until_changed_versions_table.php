<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cache_until_changed_versions', function (Blueprint $table): void {
            $table->string('table_name', 190);
            $table->string('scope_key', 512)->default('*');
            $table->unsignedBigInteger('version')->default(0);
            $table->timestamp('changed_at', 6)->nullable();
            $table->primary(['table_name', 'scope_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cache_until_changed_versions');
    }
};
