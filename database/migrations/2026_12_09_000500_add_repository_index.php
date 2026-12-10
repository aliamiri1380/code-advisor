<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['review_index_trees', 'review_index_blobs'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->string('namespace', 128);
                $table->string('version', 24);
                $table->string('oid', 64);
                $table->text('data');
                $table->primary(['namespace', 'version', 'oid']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('review_index_blobs');
        Schema::dropIfExists('review_index_trees');
    }
};
