<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
        Schema::create('organizations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 100);
            $table->json('settings')->nullable();
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
        });
        Schema::create('repositories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->foreign(['organization_id', 'team_id'])->references(['organization_id', 'id'])->on('teams');
            $table->string('name', 100);
            $table->string('target', 200);
            $table->text('source_path')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
        });
        Schema::create('review_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users');
            $table->string('status', 24);
            $table->string('base_sha', 64);
            $table->string('head_sha', 64);
            $table->text('source_path');
            $table->json('input');
            $table->boolean('dashboard_visible');
            $table->json('result')->nullable();
            $table->string('error', 350)->nullable();
            $table->timestamps();
            $table->index(['repository_id', 'dashboard_visible', 'id']);
        });
        Schema::create('issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->string('fingerprint', 64);
            $table->string('status', 24)->default('open');
            $table->boolean('acknowledged')->default(false);
            $table->json('latest_finding');
            $table->timestamps();
            $table->unique(['repository_id', 'fingerprint']);
        });
        Schema::create('issue_observations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('review_run_id')->constrained()->cascadeOnDelete();
            $table->json('finding');
            $table->timestamps();
            $table->unique(['issue_id', 'review_run_id']);
        });
        Schema::create('issue_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 24);
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        foreach (['issue_events', 'issue_observations', 'issues', 'review_runs', 'repositories', 'teams', 'organizations', 'failed_jobs', 'jobs', 'sessions', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
