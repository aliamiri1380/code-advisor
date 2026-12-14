# CodeAdvisor

CodeAdvisor reviews GitLab merge requests, server-side branches and commits, and local Git changes. The Laravel worker and PHP CLI share a review engine; the Preact dashboard shows review history, discussions, issue lifecycle, and analytics. See the [review quickstart](#review-quickstart), [architecture](ARCHITECTURE.md), and [release evidence](docs/superpowers/plans/2026-12-09-release.md).

## Run the workspace locally

### Docker Compose

Copy `.env.example` to `.env` if you don’t already have one. Set `POSTGRES_PASSWORD` to a strong password and keep your existing `APP_KEY`. For a fresh install, use `openssl rand -base64 32` and put its output after `APP_KEY=base64:` in `.env`.

```sh
docker compose up -d --build
```

Open [localhost:8000](http://127.0.0.1:8000). Compose reads `.env`, runs migrations on PostgreSQL 18, and starts the review worker and GitLab scheduler. PostgreSQL data and Laravel storage use named volumes. The PostgreSQL database starts fresh; existing SQLite data stays in its original file.

For a hosted Compose deployment, set `APP_URL` and `ASSET_URL` to the public HTTPS origin. `npm run build` builds both the Vite client assets and the Inertia SSR bundle. After building and migrating, launch the app with `exec node bin/serve-web.mjs` and set `init: true` on the app service. Laravel listens on port `8000`; Inertia SSR runs in the same container on `127.0.0.1:13714`. Set `INERTIA_SSR_ENABLED=true`, `INERTIA_SSR_URL=http://127.0.0.1:13714`, and `INERTIA_SSR_TIMEOUT=2` on that service. Run `php artisan inertia:check-ssr` inside the app container to verify the renderer. The public site is at `/` and the dashboard is at `/workspace`.

### Without Docker

Requires PHP 8.3+ with Laravel's standard extensions and PDO SQLite or PostgreSQL, Composer 2, Node.js 22.12+, and Git 2.41+. Hosted GitLab connections and custom AI provider URLs require PHP with cURL enabled (libcurl 7.59+). Hosted GitLab connections also require Git with HTTPS support.

If a VPN returns synthetic addresses for public hosts, set `CODEADVISOR_DNS_OVER_HTTPS=true` to resolve GitLab and custom AI hostnames through Cloudflare over HTTPS. Both IPv4 and IPv6 answers are still checked before connecting.

```sh
composer install
npm ci
npm run build
cp .env.example .env
touch database/database.sqlite
php artisan key:generate
php artisan migrate
php artisan serve
```

For server-rendered landing page HTML, run `php artisan inertia:start-ssr` in a second terminal. Open [localhost:8000](http://localhost:8000) for the landing page or [localhost:8000/workspace](http://localhost:8000/workspace) for the dashboard.

Run `php artisan queue:work --timeout=120` to process reviews. For GitLab discussion synchronization and publication recovery, also run `php artisan schedule:work` locally or configure `php artisan schedule:run` every minute on the host.

Use PostgreSQL for the hosted workspace and its Laravel database queue. Create the database and set `DB_CONNECTION=pgsql`, `POSTGRES_HOST`, `POSTGRES_PORT`, `POSTGRES_DB`, `POSTGRES_USER`, and `POSTGRES_PASSWORD` before migration. The local web setup above uses SQLite by default; standalone CLI history also uses SQLite.

### Configure AI and scanner stages

As a workspace administrator, open **Workspace settings → AI providers**. Choose **OpenAI / compatible** or **Anthropic (Claude)**, enter a model ID, paste your provider's API key, and click **Save provider**. For an OpenAI-compatible service, enter its public HTTPS **Provider base URL**, such as `https://api.example.com/v1`; CodeAdvisor appends `/chat/completions`. A hostname alone uses `/v1`. Leave the field blank to use [OpenAI](https://platform.openai.com/api-keys). The model must support Chat Completions JSON output or [Claude Messages](https://platform.claude.com/settings/keys) structured output, respectively. The workspace key is encrypted, available as the `default` AI profile, and used for permitted dashboard, GitLab MR, and managed CLI AI reviews. Paste a replacement key to rotate it, or choose **Remove key**. New workspaces have no key and need no file edits.

For standalone CLI AI, export `CODEADVISOR_AI_KEY`, `CODEADVISOR_AI_MODEL`, and optionally `CODEADVISOR_AI_BASE_URL` for an OpenAI-compatible chat endpoint. Private installations can opt in to legacy shared server profiles with `CODEADVISOR_ALLOW_SHARED_AI=true`; those profiles are available only to workspaces without a workspace key. Leave this off for public deployments. A repository's effective **AI profile** and **Allowed profiles** still govern access to its configured model.

The built-in `credentials` and `transport` scanners run without a model or executing repository code. They check changed text for common credential patterns, insecure dependency sources, and disabled TLS verification. Runs show stage coverage and status, including partial coverage when files or patch sections exceed limits.

Optional `gitleaks`, `semgrep`, `osv`, `trivy`, and `checkov` scanners run only when their binaries are installed and the scanner is selected in repository settings or with `--scanner`. Each tool receives a private snapshot containing only changed text files, has a wall-clock and output bound, and never executes repository code. Findings are filtered to added lines and deduplicated across tools. Per-tool status, scanned-file count, and errors appear with the run. A selected tool whose binary is not installed is reported as unavailable and does not fail the review; install the binary or disable that scanner. Set `CODEADVISOR_GITLEAKS_BIN`, `CODEADVISOR_SEMGREP_BIN`, `CODEADVISOR_OSV_BIN`, `CODEADVISOR_TRIVY_BIN`, or `CODEADVISOR_CHECKOV_BIN` to use a binary outside `PATH`. Semgrep uses the repository config when present, otherwise the `p/default` registry pack (override with `CODEADVISOR_SEMGREP_CONFIG`). Trivy updates its database from `ghcr.io/aquasecurity/trivy-db` (override with `CODEADVISOR_TRIVY_DB_REPOSITORY`).

AI review works through batches of the pinned diff and searches the repository for related callers, tests, schema, and contracts. During discovery and verification, the model can ask for a file excerpt, symbol, or line range from the same commit. Each batch gets up to two follow-up calls per pass, within the review’s existing time and call limits. Short notes carry source citations between calls. Only verified findings appear in results.

**Review depth** sets the per-request input bound: Compact 6,000, Standard 12,000, Deep 24,000. Compact uses one time and request budget. Standard and Deep can continue in another job on the same pinned commits, keeping completed work. Findings appear when the run ends. A run that cannot finish a source lookup reports **Context incomplete** and can still return verified findings. Coverage distinguishes reading the diff from returning a final review.

## Review quickstart

For the dashboard workflows, create an account, choose **Create organization**, and add a repository. A team is optional. For CLI commands, use `/path/to/CodeAdvisor/bin/codeadvisor` in place of `codeadvisor` if it isn't on your PATH. Run from the project's Git checkout.

### 1. Standalone CLI

```sh
codeadvisor review --worktree --security-only
codeadvisor review --worktree --security-only --scanner gitleaks --scanner semgrep
codeadvisor results <local-run-id>
```

`--worktree` includes staged, unstaged, and non-ignored untracked files without changing the checkout. For a committed snapshot, use `codeadvisor review --target main --commit HEAD --security-only`. Results stay in local SQLite history. To run AI review, export the [provider variables](#configure-ai-and-scanner-stages) in your shell and omit `--security-only`. The CLI runs full reviews inline; use `--quick` for a single review budget.

### 2. Managed CLI with dashboard sync

Open your repository’s **Integrations → Managed CLI**, create a token, and copy the **Bind command**. Paste the token at the hidden prompt. Then run a review and use its local run ID to upload it when you're ready:

```sh
codeadvisor bind https://codeadvisor.example.com <repository-id>
codeadvisor review --target main --security-only
codeadvisor sync <local-run-id>
```

The workspace supplies policy and any permitted AI provider. Results upload only with `sync` or an explicit `--sync` flag and when **Dashboard** delivery is on. Open **Reviews** to see the **Unverified snapshot**. The token is stored in macOS Keychain or Linux Secret Service (`secret-tool`); for noninteractive use, inject `CODEADVISOR_TOKEN`.

### 3. Review a branch or commit in the dashboard

Connect a GitLab source in **Integrations** using the next section, or have the server operator attach a clone with `php artisan codeadvisor:attach <repository-id> /absolute/path/to/clone`. Open the repository and choose **New review**. Enter a branch or commit, or leave it blank for the source’s `HEAD`. Choose AI review, security scan, or both, then select **Start review**. Set up a [workspace key](#configure-ai-and-scanner-stages) to enable AI review. With **Dashboard** delivery on, you can follow progress and open findings in **Reviews**.

### 4. Automatic and on-demand GitLab MR reviews

1. As a repository administrator, open **Integrations → GitLab connection**. Enter `gitlab.com` or your own public GitLab hostname or HTTPS origin, and your project's numeric ID. Use the instance address only, with no project path. Self-hosted instances need publicly routable DNS and a TLS certificate trusted by CodeAdvisor's server.
2. Enter a token with `read_api` and `read_repository`. To post comments, also enter a separate `api` token that can write project discussions. Choose **Connect GitLab** and copy the displayed webhook URL and secret.
3. In the GitLab project, open **Settings → Webhooks**. Paste the URL and secret, and enable **Merge request events** and **Comments**. The CodeAdvisor webhook URL must be reachable from GitLab.
4. In CodeAdvisor **Settings → Execution**, enable automatic AI review, automatic security scan, or both. AI review requires a [workspace key](#configure-ai-and-scanner-stages). Open or update an eligible MR to trigger the enabled stages. A GitLab developer can also post `@codeadvisor review` or `@codeadvisor scan` as the entire MR comment. To post results back, enable the **GitLab** destination and the desired options under **GitLab comments**. With **Dashboard** delivery enabled, open **Merge requests** in CodeAdvisor to see results and discussions.

To rotate tokens, use **Manage credentials**, then replace the webhook secret in GitLab with the newly displayed secret. The webhook URL stays the same.

Execution, GitLab comments, and delivery settings inherit independently from organization to team to repository. Each Settings page shows the effective values and any locks.

## Verification

```sh
composer test
npm run build
python3 -m unittest discover -s benchmarks
```

The [CodeRabbit benchmark](benchmarks/README.md) records current engine status separately from the archived v3 pilot, including its pinned GitHub and GitLab snapshots, saved runs, and source-blind scores. Live GitLab.com and self-hosted GitLab verification remains open.
