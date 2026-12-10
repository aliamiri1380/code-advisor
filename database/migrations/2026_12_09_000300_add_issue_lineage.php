<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->string('dashboard_status', 24)->default('open');
            $table->string('anchor_sha', 64)->nullable();
            $table->json('anchor_finding')->nullable();
            $table->string('resolved_sha', 64)->nullable();
        });
        DB::table('issues')->update(['dashboard_status' => DB::raw('status')]);
        Schema::table('issue_events', function (Blueprint $table): void {
            $table->foreignUuid('review_run_id')->nullable()->constrained()->nullOnDelete();
            $table->string('commit_sha', 64)->nullable();
        });
        Schema::table('issue_observations', function (Blueprint $table): void {
            $table->string('classification', 24)->default('known');
        });
        Schema::table('review_runs', function (Blueprint $table): void {
            $table->boolean('verified')->default(false);
            $table->string('snapshot', 16)->default('commit');
        });
        Schema::table('gitlab_notes', function (Blueprint $table): void {
            $table->foreignId('issue_id')->nullable()->constrained()->nullOnDelete();
            $table->text('decision')->nullable();
            $table->json('revisions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gitlab_notes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('issue_id');
            $table->dropColumn(['decision', 'revisions']);
        });
        Schema::table('review_runs', fn (Blueprint $table) => $table->dropColumn(['verified', 'snapshot']));
        Schema::table('issue_observations', fn (Blueprint $table) => $table->dropColumn('classification'));
        Schema::table('issue_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('review_run_id');
            $table->dropColumn('commit_sha');
        });
        Schema::table('issues', fn (Blueprint $table) => $table->dropColumn(['dashboard_status', 'anchor_sha', 'anchor_finding', 'resolved_sha']));
    }
};
