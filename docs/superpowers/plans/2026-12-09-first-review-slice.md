# First Review Slice Implementation Plan

> **For agentic workers:** Use superpowers:executing-plans to implement this plan in the current session. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Start CodeAdvisor with a runnable workspace and a repository review that works both from the dashboard and from a developer's shell.

**Architecture:** Laravel owns users, scoped workspace data, review jobs, and issue history. A Composer-autoloaded PHP package reads exact Git snapshots and returns structured review results to both Laravel and the standalone CLI. Preact uses the same-origin Laravel API.

**Tech Stack:** Laravel 13, PHP 8.3+, Preact, Vite, PostgreSQL or local SQLite, and Git.

**Spec:** `ARCHITECTURE.md`

## Global Constraints

- One review engine, independent of results delivery; no extra infrastructure for this slice.
- Never execute reviewed repository code. Read tracked committed snapshots and cap AI context; keep provider API keys in environment-injected secrets.
- Dashboard visibility and persistence are independent; all workspace objects are scoped to an authorized organization.
- The first slice uses operator-registered local Git sources and lexical cross-file retrieval. GitLab event intake/publication, managed CLI sync, semantic indexing, and the paired CodeRabbit benchmark remain release requirements.

## Review Focus

- A review must find evidence in an unchanged file and must ignore a dirty working copy when reviewing a commit (engine fixture).
- A secret-shaped value must never appear in the provider prompt or scan result (engine fixture).
- A reviewer from a different organization must not be able to list or access private data (workspace API test).
- Turning off dashboard delivery must leave internal issue memory intact while hiding reports (workspace API test).
- A repeated finding must produce one issue and multiple observations (workspace API test).

### Task 1: Shared engine and CLI

**Files:** `composer.json`, `.env.example`, `phpunit.xml`, `packages/review/src/{GitRepository,ContextBuilder,SecretScanner,AiReviewer,OpenAiReviewer,ReviewEngine}.php`, `bin/codeadvisor`, `tests/Unit/ReviewEngineTest.php`, `tests/Support/GitFixture.php`.

**Interfaces:** `CodeAdvisor\Review\ReviewEngine::review(GitRepository $git, string $target, string $head = 'HEAD', bool $ai = true, bool $security = false, int $contextBudget = 12000, array $history = []): array`. Result keys: `base`, `head`, `stages`, `summary`, `findings`, and `context`. A finding includes `source`, `rule`, `severity`, `title`, `description`, `path`, and `line`.

- [x] Add `test_review_uses_committed_cross_file_context_and_redacts_secrets` and `test_security_only_is_a_real_scan`: assert the unchanged caller is available, dirty code is absent, and a simulated credential is found but absent from output and prompts.
- [x] Run `vendor/bin/phpunit tests/Unit/ReviewEngineTest.php`; expect failure because the shared engine has not been built.
- [x] Implement Git snapshot reads, bounded contextual retrieval, credential pattern scanning and redaction, the OpenAI-compatible adapter, and a CLI with `--target`, `--commit`, `--security`, `--security-only`, and `--json`.
- [x] Rerun the engine tests; exercise `bin/codeadvisor review` on a disposable repository with a real pair of commits.

### Task 2: Laravel workspace and dashboard review jobs

**Files:** `bootstrap/app.php`, `artisan`, `public/index.php`, `config/codeadvisor.php`, `config/queue.php`, `routes/{web,console}.php`, `database/migrations/`, `app/Models/`, `app/Http/Controllers/{SessionController,WorkspaceController}.php`, `app/Reviews/{ReviewPolicy,RunReview}.php`, `tests/Feature/WorkspaceTest.php`.

**Interfaces:** Session API under `/api/session`; workspace under `/api/organizations/{organization}` with `teams`, `repositories`, and repository-scoped `settings`, `runs`, and `issues`. `php artisan codeadvisor:attach <repository> <git-path>` accepts a source only from the operator. `RunReview` consumes a persisted run ID and the shared engine result.

- [x] Add `test_workspace_is_tenant_scoped`, `test_review_results_and_issue_lifecycle_are_persistent`, and `test_disabled_dashboard_delivery_preserves_private_issue_memory`. Assert exact response codes and inspect issue and observation counts.
- [x] Run `vendor/bin/phpunit tests/Feature/WorkspaceTest.php`; expect failure until routes and models are implemented.
- [x] Add session auth, tenant-scoped workspace creation and listing, effective policies and settings updates, Git source registration, database-backed run jobs, deduplication and audit events, and permission-checked results and triage.
- [x] Rerun the workspace tests with SQLite and migrate PostgreSQL against an isolated local database if available.

### Task 3: Preact dashboard

**Files:** `package.json`, `vite.config.js`, `resources/views/workspace.blade.php`, `resources/js/{app,workspace,repository}.jsx`, `resources/css/app.css`, `README.md`.

**Interfaces:** Same-origin JSON requests with Laravel's CSRF token. The workspace bootstrap response contains owned organizations, teams, and repositories. Repository detail fetches runs, settings, and visible issues.

- [x] Define the end-to-end check: register or sign in, create an organization, team, and repository, start a scan of the attached fixture, view the resulting issue, and acknowledge it.
- [x] Implement the Preact views and form/error states. Document setup, source attachment, queue operation, and the CLI.
- [x] Run `npm run build`, the PHP suite, and the end-to-end check against a local server. Record which release checks are still pending.

The full PHP suite passed on SQLite and PostgreSQL (7 tests, 64 assertions on each), and the Preact production build succeeded. The browser check used the database queue and an attached committed Git fixture. The CLI also passed against the fixture on its own and with a local OpenAI-compatible test endpoint.

This milestone provides building blocks for the release checks. GitLab intake, comments, self-hosted connections and delivery combinations; managed CLI sync; incremental semantic indexing; human discussion history; cross-MR lifecycle and analytics; and the measured CodeRabbit benchmark remain required for release.
