<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gitlab_notes', fn (Blueprint $table) => $table->foreignId('decision_by')->nullable()->constrained('users')->nullOnDelete());
        Schema::table('gitlab_merge_requests', function (Blueprint $table): void {
            $table->timestamp('remote_updated_at')->nullable();
            $table->timestamp('notes_synced_at')->nullable();
            $table->string('merge_sha', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gitlab_notes', fn (Blueprint $table) => $table->dropConstrainedForeignId('decision_by'));
        Schema::table('gitlab_merge_requests', fn (Blueprint $table) => $table->dropColumn(['remote_updated_at', 'notes_synced_at', 'merge_sha']));
    }
};
