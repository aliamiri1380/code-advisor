<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gitlab_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('repository_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('origin', 240);
            $table->unsignedBigInteger('project_id');
            $table->string('project_path', 500);
            $table->string('default_branch', 200);
            $table->text('read_token')->nullable();
            $table->text('write_token')->nullable();
            $table->unsignedBigInteger('writer_id')->nullable();
            $table->string('webhook_hash', 64)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'origin', 'project_id']);
        });
        Schema::create('gitlab_merge_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('gitlab_connection_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('iid');
            $table->string('title', 300);
            $table->string('state', 20);
            $table->string('target_branch', 200);
            $table->json('labels');
            $table->json('refs')->nullable();
            $table->timestamps();
            $table->unique(['gitlab_connection_id', 'iid']);
        });
        Schema::create('gitlab_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gitlab_merge_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('remote_id');
            $table->string('thread', 100);
            $table->unsignedBigInteger('author_id')->nullable();
            $table->string('author', 150);
            $table->text('body');
            $table->json('position')->nullable();
            $table->boolean('resolved');
            $table->boolean('codeadvisor');
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['gitlab_merge_request_id', 'remote_id']);
        });
        Schema::create('gitlab_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('gitlab_connection_id')->constrained()->cascadeOnDelete();
            $table->string('event_key', 64);
            $table->json('input');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['gitlab_connection_id', 'event_key']);
        });
        Schema::table('review_runs', function (Blueprint $table): void {
            $table->foreignId('gitlab_merge_request_id')->nullable()->constrained()->nullOnDelete();
            $table->string('trigger', 24)->default('dashboard');
            $table->string('trigger_key', 64)->nullable();
            $table->json('policy')->nullable();
            $table->boolean('cli_visible')->default(false);
            $table->string('gitlab_status', 24)->default('skipped');
            $table->unique(['repository_id', 'trigger_key']);
        });
    }

    public function down(): void
    {
        Schema::table('review_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('gitlab_merge_request_id');
            $table->dropUnique(['repository_id', 'trigger_key']);
            $table->dropColumn(['trigger', 'trigger_key', 'policy', 'cli_visible', 'gitlab_status']);
        });
        foreach (['gitlab_events', 'gitlab_notes', 'gitlab_merge_requests', 'gitlab_connections'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
