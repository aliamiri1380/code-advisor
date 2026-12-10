<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->string('ai_provider', 24)->nullable();
            $table->string('ai_model', 150)->nullable();
            $table->text('ai_api_key')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn(['ai_provider', 'ai_model', 'ai_api_key']));
    }
};
