[![CI](https://github.com/aliamiri1380/code-advisor/actions/workflows/ci.yml/badge.svg)](https://github.com/aliamiri1380/code-advisor/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

# CodeAdvisor

**CodeAdvisor is an open-source, self-hosted code review workspace.** It reviews GitLab merge requests, branches and commits from a web dashboard, and local Git changes from a CLI — all through one shared PHP review engine. It also exposes an MCP server and JSON API for AI agents.

**Project site / live demo:** [codeadvisor.roxon.ir](https://codeadvisor.roxon.ir)

AI findings are checked against repository evidence before they are reported. Security scanners run independently of the AI. Issues keep stable identities across reviews, fixes, and regressions, and results can be delivered to GitLab, the dashboard, and the CLI independently.

**Quick links:** [Quick start](#quick-start) · [Features](#what-codeadvisor-does) · [MCP & API](#api-keys-and-mcp-server) · [Architecture](#architecture) · [Docker self-hosting](#self-hosting-with-docker-compose) · [CLI](#command-line-interface) · [GitLab (beta)](#gitlab-integration-beta) · [Local development](#local-development-without-docker) · [Contributing](CONTRIBUTING.md) · [Security](SECURITY.md) · [Changelog](CHANGELOG.md) · [Architecture deep-dive](ARCHITECTURE.md)

## At a glance

| Area | What you get |
| --- | --- |
| **Review entry points** | GitLab merge requests, dashboard branch/commit reviews, local and managed CLI |
| **AI providers** | OpenAI, any public HTTPS OpenAI-compatible endpoint, and Anthropic Claude; workspace-scoped encrypted keys |
| **AI review** | Repository-wide indexing, batched diffs, caller/test/contract lookup, source verification, resumable depth levels |
| **Security scanning** | Built-in credential and transport scanners plus **Gitleaks, Semgrep, OSV-Scanner, Trivy, and Checkov** |
| **Issue lifecycle** | Durable issue IDs, observations, evidence, open/known/resolved/reintroduced/dismissed/accepted-risk states |
| **Workspace policy** | Organizations → teams → repositories with inheritance, overrides, locks, and independent destinations |
| **Delivery** | GitLab comments, dashboard, and CLI delivery are separate switches; managed CLI sync is opt-in |
| **Agent integration** | Streamable HTTP MCP server at `/mcp` and matching JSON API at `/api/v1`, with scoped expiring API keys, audit logs, and configurable per-key rate limits |
| **Self-hosting** | One `docker compose up -d --build` (or the prebuilt multi-arch GHCR image) starts the app, worker, scheduler, PostgreSQL 18, and all scanners |

## Screenshots

![CodeAdvisor landing page](docs/screenshots/landing.png)

| Review workspace | Issue tracking |
| --- | --- |
| ![CodeAdvisor review workspace](docs/screenshots/workspace.png) | ![CodeAdvisor issues list](docs/screenshots/issues.png) |

![API keys panel](docs/screenshots/api-keys.png)

## Quick start

You need [Docker Engine](https://docs.docker.com/engine/install/) with Docker Compose v2 (Docker Desktop on macOS/Windows works too). Linux `amd64` and `arm64` are both supported.

```sh
git clone https://github.com/aliamiri1380/code-advisor.git
cd code-advisor
docker compose up -d --build
```

Or use the prebuilt multi-arch image from GitHub Container Registry (published on version tags):

```sh
export CODEADVISOR_IMAGE=ghcr.io/aliamiri1380/codeadvisor:latest
docker compose pull
docker compose up -d
```

Open **http://localhost:8000** for the landing page or **http://localhost:8000/workspace** for the dashboard.

No `.env` file is required for a local start:

- Compose starts PostgreSQL 18 and runs Laravel migrations automatically.
- On the first start, CodeAdvisor generates a random `APP_KEY` and persists it in the shared `app-storage` volume. All services use the same key.
- The PostgreSQL password defaults to `codeadvisor` for local use. **Set a strong `POSTGRES_PASSWORD` before exposing CodeAdvisor to a network.**
- The app binds to `127.0.0.1` by default. Set `APP_BIND=0.0.0.0` or put a reverse proxy in front of it for remote access.
- The Docker build verifies the native scanner binaries (Gitleaks, OSV-Scanner, Trivy) against their published SHA-256 checksums, verifies the Composer installer signature, and pins the base images by digest.
- Standard security headers (CSP, HSTS over HTTPS, frame protection, and nosniff) are enabled by default. The session cookie is marked `Secure` automatically when `APP_URL` uses HTTPS.

### First steps in the UI

1. Open `/workspace` and create an account.
2. Create an organization, then add a repository (a team is optional).
3. Open **Workspace settings → AI providers** and save an OpenAI, OpenAI-compatible, or Anthropic API key to enable AI reviews. Security-only scans work without an AI key.
4. Add code to review:
   - connect a GitLab project under **Integrations → GitLab connection** (GitLab integration is in beta), or
   - for a server-side clone, run `docker compose exec codeadvisor-app php artisan codeadvisor:attach <repository-id> /path/in/container`, or
   - use the [CLI](#command-line-interface) from your local checkout.
5. Open the repository and choose **New review**, or enable automatic/command-triggered GitLab reviews in **Settings → Execution**.
6. To connect an AI agent or script, create a key under **Workspace settings → API keys** and follow [API keys and MCP server](#api-keys-and-mcp-server).

### Confirm the scanners are installed

The Docker image includes every external scanner used by CodeAdvisor:

```sh
docker compose exec codeadvisor-worker sh -lc \
  'gitleaks version && semgrep --version && osv-scanner --version && trivy --version && checkov --version'
```

The Trivy vulnerability database is pre-cached in the image and persisted in the `trivy-cache` volume. See [Self-hosting with Docker Compose](#self-hosting-with-docker-compose) for details.

---

## What CodeAdvisor does

### Three interfaces, one review engine

- **GitLab merge requests** — automatic reviews on eligible MR updates, plus `@codeadvisor review` and `@codeadvisor scan` comments from authorized users. Results and discussions can sync both ways.
- **Web dashboard** — review a branch or commit against the target branch's merge base, browse review history, triage issues, manage policy, inspect analytics, and connect GitLab/AI providers.
- **Command-line interface** — review committed changes or the current worktree locally. Run standalone with local history, or bind to a workspace for shared policy, providers, and explicit result sync.

### Repository-aware AI review

- **Pinned snapshots.** Every run records the exact base and head commits, trigger, policy revision, and requested stages.
- **Repository-wide context.** The engine indexes files, symbols, declarations, imports, lexical/concept matches, and related tests/contracts. Context lookups can retrieve a file excerpt, symbol, or line range from the same pinned commit during discovery and verification.
- **Batched diffs and retries.** Large changes are split into batches with preserved line numbers. Standard and Deep runs can checkpoint completed work and continue in another job on the same commits.
- **Verified findings only.** Candidates are rechecked against visible, numbered head lines before being reported. Findings carry source evidence and coverage details; incomplete context is shown explicitly rather than reported as a clean result.
- **Review depth.** Compact (6,000 input tokens), Standard (12,000), and Deep (24,000) control per-request context and whether work can continue across jobs.
- **Prompt-injection boundaries.** Code, discussions, and model output are treated as data. Only authorized settings can supply policy, credentials, permissions, or write actions.

### Security scanning

Two built-in scanners require no external binary or AI key:

- **`credentials`** — common credential patterns in changed text.
- **`transport`** — insecure dependency sources and disabled TLS verification.

Five optional external scanners are installed in the Docker image and can be selected per repository or per CLI run:

| Scanner | Purpose |
| --- | --- |
| **Gitleaks** | Secret detection |
| **Semgrep** | Static analysis (SAST) |
| **OSV-Scanner** | Dependency vulnerabilities |
| **Trivy** | Vulnerabilities, misconfigurations, and secrets |
| **Checkov** | Infrastructure-as-code checks |

External scanners receive a private snapshot containing only changed text files. Repository code is never executed for scanning, credentials are scrubbed from the tool environment, output is bounded, findings are anchored to added lines, and duplicate findings across tools are collapsed. Each run reports per-tool status, scanned file count, and errors. A selected tool whose binary is missing is reported as **unavailable** without failing the review.

### Persistent issues and lifecycle

- Review runs produce observations that are matched to durable repository-scoped **issues** using rule/evidence, symbols, affected code, and Git rename/lineage information.
- Issues track status: **open**, **resolved**, **reintroduced**, **dismissed**, **accepted risk**, and **under investigation**.
- Each status change records a lifecycle event with evidence or an authorized actor.
- A later observation of an unresolved issue is classified as **known**; a verified fix followed by a reappearing issue becomes a **reintroduced** regression without losing the original issue ID.
- Human GitLab threads and discussions can be linked to issues or promoted into them, and prior decisions are available as repository context.

### Organizations, teams, and inherited policy

- Organizations contain teams and repositories. A repository is owned by a team or inherits directly from its organization.
- Roles (`viewer`, `reviewer`, `admin`) are checked for workspace navigation, API access, background execution, delivery, enrichment, and analytics.
- Settings resolve field by field: **product defaults → organization → owning team → repository**. Every field can inherit, override, or be locked; effective values and their source are visible in the UI.
- Policy areas include:
  - **Execution** — automatic AI/security stages, every-MR vs selected-MR coverage, cadence, review depth, and local CLI permission.
  - **GitLab comments** — AI findings, scanner findings, summaries, and inline comments.
  - **Destinations** — GitLab, dashboard, and CLI, each independently switchable; managed CLI sync is always opt-in.
  - **Review and model policy** — review rules, scanner selection, context/model budgets, and allowed provider profiles.

### Independent delivery and delivery-aware analytics

- A result is persisted in one transaction with its delivery work. GitLab publication, dashboard visibility, and CLI access are independent destinations; failure in one delivery path does not block the others.
- Dashboard analytics count distinct issue IDs, unresolved/resolved issues, accepted risk and dismissed issues separately, introductions, known issues, regressions, severity, source attribution, and trends — all filtered by delivery and access rules.
- Standalone CLI history stays on the developer's machine. Managed CLI uploads happen only on explicit `sync`/`--sync` and only when Dashboard delivery is enabled. Synced snapshots from unpushed commits are marked **unverified** and cannot establish a verified fix or regression.

### Bring your own AI provider

- Workspace administrators configure one encrypted key and model in the dashboard.
- Supports:
  - OpenAI,
  - OpenAI-compatible Chat Completions endpoints with a public HTTPS base URL, and
  - Anthropic Claude via native Messages.
- Custom GitLab and AI hostnames are validated and DNS-pinned to public IP addresses per request; TLS verification is enforced and redirects are refused.
- Private installations can opt in to shared server-side profiles with `CODEADVISOR_ALLOW_SHARED_AI=true` for workspaces without their own key. Leave this off for public deployments.

---

## Architecture

CodeAdvisor is a modular Laravel monolith plus a shared PHP review package. The Laravel app and the CLI both load the same `packages/review` engine, so policy, context selection, scanning, and finding rules do not drift between surfaces.

### System map

```mermaid
flowchart TB
    subgraph Clients["Clients & integrations"]
        GL["GitLab MRs<br/>webhooks, comments, discussions"]
        WEB["Browser<br/>landing page + dashboard"]
        CLI["codeadvisor CLI<br/>standalone or managed"]
    end

    subgraph Compose["Docker Compose project: codeadvisor"]
        APP["codeadvisor-app<br/>Laravel HTTP API + Inertia SSR<br/>port 8000; SSR on 127.0.0.1:13714"]
        WORKER["codeadvisor-worker<br/>queue:work<br/>reviews, scanners, delivery"]
        SCHED["codeadvisor-scheduler<br/>schedule:work<br/>GitLab sync + publish recovery"]
        DB[("PostgreSQL 18<br/>workspace data, queue, cache, index")]
        STORAGE[("app-storage volume<br/>APP_KEY, storage, Git mirrors")]
        TRIVY[("trivy-cache volume<br/>vulnerability DB")]
    end

    subgraph Engine["Shared PHP review engine — packages/review"]
        ENG["ReviewEngine<br/>pin snapshot + orchestrate stages"]
        IDX["ReviewIndex + context<br/>symbols, declarations, imports, batches"]
        AIR["AI review + verification<br/>discovery, context lookups, cited findings"]
        SEC["Built-in security<br/>credentials + transport"]
        EXT["ExternalScan adapters<br/>Gitleaks, Semgrep, OSV, Trivy, Checkov"]
        ENG --> IDX
        ENG --> AIR
        ENG --> SEC
        ENG --> EXT
    end

    subgraph Laravel["Laravel application"]
        ISSUES["Issue tracker + delivery<br/>stable issues, lineage, destinations"]
    end

    subgraph External["External services"]
        AIAPI["OpenAI / compatible / Anthropic"]
        GITLAB["GitLab API + Git over HTTPS"]
        REG["Scanner registries + vulnerability DBs"]
    end

    GL -->|webhook / command| APP
    WEB -->|HTTPS| APP
    CLI -->|managed policy, sync, results| APP
    APP --> DB
    APP --> STORAGE
    APP -->|queue jobs| DB
    WORKER -->|database queue| DB
    WORKER --> STORAGE
    WORKER --> TRIVY
    SCHED --> DB
    WORKER --> ENG
    CLI -->|standalone engine| ENG
    ENG --> ISSUES
    ISSUES --> DB
    ISSUES -->|comments| GITLAB
    AIR --> AIAPI
    APP --> GITLAB
    EXT --> REG
```

### Review engine pipeline

```mermaid
flowchart TB
    A["Pin the input<br/>repository, trigger, base/head SHAs, policy revision"] --> B["Inventory and index the pinned tree<br/>files, symbols, declarations, imports, related domains"]
    B --> C["Split the diff into batches<br/>preserve old/new line numbers; apply depth budget"]
    C --> D["Security stage (optional)"]
    D --> D1["Built-in scanners<br/>credentials + transport"]
    D --> D2["Private changed-text snapshot<br/>scrubbed env, wall-clock + output limits"]
    D2 --> D3["Gitleaks · Semgrep · OSV-Scanner · Trivy · Checkov"]
    D1 --> F["Normalize, anchor to added lines, deduplicate"]
    D3 --> F
    C --> E["AI stage (optional)"]
    E --> E1["Discovery requests<br/>diff batch + ranked repository context"]
    E1 --> E2["Context lookups<br/>file · symbol · line range from the same commit"]
    E2 --> E1
    E1 --> E3["Verification pass<br/>check each candidate against numbered head lines"]
    E3 --> E4["Verified AI findings"]
    F --> G["Persist run + issue observations<br/>open · known · resolved · reintroduced"]
    E4 --> G
    G --> H["Deliver independently<br/>GitLab comments · Dashboard · CLI"]
```

### Repository map

| Path | Responsibility |
| --- | --- |
| `app/Http/Controllers` | Workspace, review, GitLab, AI provider, CLI token, analytics, and session APIs |
| `app/Workspace` | Membership, roles, tenant-scoped access checks, policy resolution helpers |
| `app/Reviews` | Jobs, provider registry, policy, repository memory, issue tracking |
| `app/GitLab` | GitLab client, origin validation, bare mirrors, webhook intake, publishing, sync |
| `app/Network` | Public HTTPS origin validation, DNS pinning, optional DNS-over-HTTPS |
| `app/Models` | Eloquent models for organizations, repositories, runs, issues, GitLab data, CLI tokens |
| `packages/review/src` | Shared review engine: `ReviewEngine`, `ReviewIndex`, AI reviewers, context lookup, scanners, issue evidence, local store, CLI client |
| `resources/js`, `resources/css`, `resources/views` | Preact + HeroUI v3 + Inertia client dashboard and landing page, SSR entry, styles |
| `bin/codeadvisor` | Standalone and managed CLI executable |
| `bin/serve-web.mjs` | Starts the Inertia SSR process and Laravel server together in one container |
| `bin/docker-entrypoint.sh` | Prepares shared volumes and persists a generated `APP_KEY` |
| `database/migrations` | PostgreSQL/SQLite schema for all platform tables |
| `routes/web.php`, `routes/api.php`, `routes/console.php` | Web/API routes, webhook and CLI endpoints, Artisan commands and schedule |
| `tests`, `benchmarks` | PHPUnit suite, frontend compatibility test, reproducible benchmark tooling and archived runs |
| `docs/openapi.yaml` | OpenAPI 3.1 description of `/api/v1` |
| `Dockerfile`, `docker-compose.yml` | Self-hosting image and four-service Compose stack |
| `CONTRIBUTING.md`, `SECURITY.md`, `CODE_OF_CONDUCT.md`, `CHANGELOG.md` | Contribution, security reporting, community, and release documentation |

For the full design requirements and lifecycle rules, see [ARCHITECTURE.md](ARCHITECTURE.md).

---

## Self-hosting with Docker Compose

### What the image installs

The multi-stage `Dockerfile` builds the client and SSR bundles on Node 22, then creates a PHP 8.3 runtime with:

- PHP extensions: `pcntl`, `pdo_pgsql`, `mbstring`, plus the standard Laravel extensions;
- Git 2.41+ with HTTPS support;
- Node.js 22 for the Inertia SSR server;
- external scanners on `PATH`: **Gitleaks**, **Semgrep**, **OSV-Scanner**, **Trivy**, and **Checkov**;
- Python 3 virtual environment for Semgrep and Checkov;
- a pre-cached Trivy vulnerability database in `/var/cache/trivy` (persisted in the `trivy-cache` volume);
- pinned scanner versions as Docker build arguments (overridable with `--build-arg`), SHA-256 verification for downloaded binaries, signature verification for the Composer installer, and base images pinned by digest.

Semgrep and Checkov run from `/opt/codeadvisor-scanners`; the other scanners are native binaries in `/usr/local/bin`.

### Services and volumes

| Service | Role |
| --- | --- |
| `codeadvisor-app` | Runs migrations, Laravel on port `8000`, and the Inertia SSR server on `127.0.0.1:13714`. Uses `init: true` and a `/up` healthcheck. |
| `codeadvisor-worker` | Processes the database queue (`queue:work`) for AI reviews, security scans, and GitLab delivery. Mounts the Trivy cache. |
| `codeadvisor-scheduler` | Runs `schedule:work` for GitLab synchronization and pending publication recovery. |
| `db` | PostgreSQL 18 Alpine. Not published to the host by default. |

| Volume | Contents |
| --- | --- |
| `app-storage` | Generated `APP_KEY`, Laravel storage, logs, and bare GitLab mirrors |
| `trivy-cache` | Trivy vulnerability database cache |
| `db-data` | PostgreSQL data |

### Configuration

Compose reads variables from your shell or a `.env` file in the project root. All values have working defaults for a local install.

| Variable | Default | Purpose |
| --- | --- | --- |
| `APP_PORT` | `8000` | Host port published by `codeadvisor-app` |
| `APP_BIND` | `127.0.0.1` | Host interface to bind; use `0.0.0.0` to expose directly |
| `APP_URL` | `http://localhost:8000` | Public origin used in links, canonical URLs, webhooks, and HSTS/secure-cookie defaults. Set this to your public HTTPS origin in production. |
| `ASSET_URL` | _(empty)_ | Optional public asset origin when assets are served separately |
| `SESSION_SECURE_COOKIE` | _(auto)_ | Defaults to `true` when `APP_URL` starts with `https://`, otherwise `false`. Override only for unusual proxy setups. |
| `CODEADVISOR_IMAGE` | `codeadvisor:local` | Compose image reference. Set to `ghcr.io/aliamiri1380/codeadvisor:latest` (or a version tag) to use the prebuilt image. |
| `APP_KEY` | _(generated)_ | Laravel encryption key; if set, overrides the persisted generated key |
| `APP_ENV` | `production` | Laravel environment; `.env.example` sets `local` for non-Docker development |
| `APP_DEBUG` | `false` | Never enable in production |
| `POSTGRES_DB` | `codeadvisor` | Database name |
| `POSTGRES_USER` | `codeadvisor` | Database user |
| `POSTGRES_PASSWORD` | `codeadvisor` | **Change for any shared or public server** |
| `CODEADVISOR_DNS_OVER_HTTPS` | `false` | Resolve public GitLab/AI hostnames through Cloudflare DoH for networks returning synthetic IPs |
| `CODEADVISOR_ALLOW_SHARED_AI` | `false` | Enable legacy shared server AI profiles for workspaces without a workspace key |
| `CODEADVISOR_AI_KEY` | _(empty)_ | Only needed for shared server profiles or standalone CLI usage |
| `CODEADVISOR_AI_MODEL`, `CODEADVISOR_AI_BASE_URL` | `gpt-4.1-mini`, OpenAI | Shared server AI profile defaults |
| `CODEADVISOR_MCP_RATE_LIMIT` | `200` | Requests per minute per API key for `/mcp` and `/api/v1` (forwarded by Compose) |
| `CODEADVISOR_SEMGREP_CONFIG` | repository config or `p/default` | Override the Semgrep ruleset; repository `.semgrep.yml` files are mounted automatically |
| `CODEADVISOR_TRIVY_DB_REPOSITORY` | `ghcr.io/aquasecurity/trivy-db` | Trivy vulnerability DB source; point to a reachable mirror if GHCR is blocked |
| `INERTIA_SSR_ENABLED` | `true` | Enable server-side rendering for the landing page |

Build arguments (use with `docker compose build --build-arg ...`):

| Argument | Default | Notes |
| --- | --- | --- |
| `GITLEAKS_VERSION` | `8.30.1` | GitHub release version |
| `OSV_SCANNER_VERSION` | `2.8.0` | GitHub release version |
| `TRIVY_VERSION` | `0.77.0` | GitHub release version |
| `SEMGREP_VERSION` | `1.190.0` | PyPI version |
| `CHECKOV_VERSION` | `3.4.15` | PyPI version |
| `PIP_INDEX_URL` | `https://pypi.org/simple` | Override with a PyPI mirror on restricted networks |
| `TRIVY_DB_REPOSITORY` | `ghcr.io/aquasecurity/trivy-db` | Source used while pre-caching the DB |
| `TRIVY_PRECACHE` | `true` | Set to `false` to skip the DB download during image build |

### Public server checklist

- Set `APP_URL` and `ASSET_URL` to the public HTTPS origin, e.g. `https://codeadvisor.example.com`. Do not leave `APP_URL` as `localhost` in production: it controls canonical/OG URLs, sitemap and robots links, HSTS, and secure session cookies.
- Verify after deployment that `https://your-host/` returns `Content-Security-Policy`, `Strict-Transport-Security`, `X-Content-Type-Options`, `X-Frame-Options`, and `Referrer-Policy` headers, and that `Set-Cookie` includes `Secure`.
- Set a strong `POSTGRES_PASSWORD` and an explicit `APP_KEY` if you manage secrets outside the volume. To generate one:
  ```sh
  printf 'base64:%s\n' "$(openssl rand -base64 32)"
  ```
- Terminate TLS with a reverse proxy (Caddy, Nginx, Traefik, etc.) and forward to `127.0.0.1:8000`; keep `APP_BIND=127.0.0.1` unless the proxy runs in another container/network.
- The CodeAdvisor webhook URL must be reachable from GitLab. GitLab.com and self-hosted GitLab instances must have publicly routable DNS and trusted TLS certificates.
- The container needs outbound HTTPS for selected AI providers, GitLab API/Git operations, Semgrep registry rules (`p/default`), OSV data, and Trivy DB updates. If egress is restricted:
  - use repository-local scanner configs (`.semgrep.yml`, `.gitleaks.toml`, `osv-scanner.toml`, `trivy.yaml`) or `CODEADVISOR_SEMGREP_CONFIG`,
  - set `CODEADVISOR_TRIVY_DB_REPOSITORY` to an internal Trivy DB mirror, and
  - pre-cache the DB at build time with `TRIVY_DB_REPOSITORY=<mirror>`.
- Keep `APP_DEBUG=false` and leave `CODEADVISOR_ALLOW_SHARED_AI=false` unless you intentionally operate a private shared-key deployment.

### Operations

```sh
# Follow application and worker logs
docker compose logs -f codeadvisor-app codeadvisor-worker codeadvisor-scheduler

# Update source and rebuild/restart everything
git pull
docker compose up -d --build

# Open a shell in the worker (for scanner checks or Artisan commands)
docker compose exec codeadvisor-worker sh

# Run an Artisan command
docker compose exec codeadvisor-app php artisan inertia:check-ssr

# Back up PostgreSQL
docker compose exec -T db pg_dump -U codeadvisor codeadvisor > codeadvisor.sql

# Stop without deleting data volumes
docker compose down

# Delete containers and all stored data (irreversible)
docker compose down -v
```

The deployment workflow in `.github/workflows/deploy.yml` is manual (`workflow_dispatch`) and expects the repository secrets `SERVER_HOST`, `SERVER_USER`, `SERVER_PORT`, and `SERVER_SSH_KEY`. It updates `/home/CodeAdvisor` and runs `docker compose up --build --force-recreate` for `codeadvisor-app`, `codeadvisor-worker`, and `codeadvisor-scheduler`. On a server that updates from Git, run `docker compose up -d --build` after pulling so the image picks up code and scanner changes.

Prebuilt images are published to `ghcr.io/aliamiri1380/codeadvisor` for `linux/amd64` and `linux/arm64` by `.github/workflows/publish.yml` on `v*` tags, which also creates the GitHub release. Make the GHCR package public in GitHub package settings after the first publish if you want anonymous `docker compose pull` access.

### Scanner notes and limits

- Repository settings choose which scanners run for dashboard/GitLab reviews; CLI runs use the repository policy plus `--scanner <name>`.
- External scanners have wall-clock, file-count, total-byte, and output-size limits. The run UI shows per-tool `completed`, `partial`, `timed_out`, `failed`, `skipped`, or `unavailable` status.
- Gitleaks, Semgrep, OSV-Scanner, Trivy, and Checkov run with explicit binary paths from `PATH`. Set `CODEADVISOR_<TOOL>_BIN` only if you need a custom path; an explicit path is authoritative.
- Trivy uses `ghcr.io/aquasecurity/trivy-db` and the shared `trivy-cache` volume. On the first run after a rebuild, Trivy may refresh the database if it is older than its update interval.
- Checkov and Trivy are heavier than the other scanners; on very large snapshots they may approach the per-tool time limit. Reduce review scope, raise limits in `ExternalScan.php`, or run them selectively if needed. Trivy's pre-cached DB removes the largest first-run delay.

---

## Configure AI providers

As a workspace administrator, open **Workspace settings → AI providers**:

1. Choose **OpenAI / compatible** or **Anthropic (Claude)**.
2. Enter the model ID and API key.
3. For an OpenAI-compatible provider, enter a public HTTPS base URL (for example `https://api.example.com/v1`). CodeAdvisor appends `/chat/completions`; a hostname alone uses `/v1`. Leave it blank for OpenAI.
4. Save. The key is encrypted at rest and becomes the `default` profile wherever repository policy allows it.

The model must support Chat Completions JSON output or Claude Messages structured output, depending on the provider. Rotate by pasting a new key, or remove the key entirely.

For standalone CLI AI, export environment variables instead:

```sh
export CODEADVISOR_AI_KEY=...
export CODEADVISOR_AI_MODEL=gpt-4.1-mini
export CODEADVISOR_AI_BASE_URL=https://api.openai.com/v1
```

Private installations may opt in to shared server profiles with `CODEADVISOR_ALLOW_SHARED_AI=true`; these apply only to workspaces without their own key. Repository-level **AI profile** and **Allowed profiles** policy still controls access.

---

## Command-line interface

Use `/path/to/CodeAdvisor/bin/codeadvisor` if the CLI is not on your `PATH`. Run commands from the Git checkout you want to review.

### Standalone CLI

```sh
codeadvisor review --worktree --security-only
codeadvisor review --worktree --security-only --scanner gitleaks --scanner semgrep
codeadvisor results <local-run-id>
```

- `--worktree` includes staged, unstaged, and non-ignored untracked files without modifying the checkout.
- For a committed snapshot, use `codeadvisor review --target main --commit HEAD --security-only`.
- Omit `--security-only` to run AI review after exporting provider variables. Use `--quick` for a single compact budget, and `--json` for machine-readable output.
- Standalone history, incremental indexes, and issue records live in local SQLite under `~/.local/state/codeadvisor` (override with `CODEADVISOR_STATE_DIR`). Nothing is uploaded unless you sync.

### Managed CLI with dashboard sync

1. In the dashboard, open your repository's **Integrations → Managed CLI**.
2. Create a token and copy the **Bind command**.
3. Paste the token at the hidden prompt.

```sh
codeadvisor bind https://codeadvisor.example.com <repository-id>
codeadvisor review --target main --security-only
codeadvisor sync <local-run-id>
```

The workspace supplies effective policy and any permitted AI provider. Results upload only with `sync` or `--sync` and only when **Dashboard** delivery is enabled. Synced local runs appear as **Unverified snapshots** when the commit is not known to the server. The token is stored in macOS Keychain or Linux Secret Service (`secret-tool`); for non-interactive use, inject `CODEADVISOR_TOKEN`.

---

## API keys and MCP server

CodeAdvisor exposes a stateless Streamable HTTP MCP server at `/mcp`, plus a matching JSON API under `/api/v1`, authenticated with user-owned API keys. The OpenAPI description is in [`docs/openapi.yaml`](docs/openapi.yaml).

1. Open **Workspace settings → API keys** and create a key. Choose **Read only** or **Read and write** and a required expiry date (up to ten years ahead).
2. Copy the key immediately; it is shown once and stored hashed.
3. Send it in the `X-API-Key` or `API-Key` header, or as `Authorization: Bearer <key>` for MCP clients. Query-string tokens are rejected, and conflicting credentials fail with `401`.

Example MCP client configuration (the JSON shape used by Cursor and compatible clients; VS Code uses the same fields under `servers` in `.vscode/mcp.json`):

```json
{
  "mcpServers": {
    "codeadvisor": {
      "type": "http",
      "url": "https://codeadvisor.example.com/mcp",
      "headers": { "X-API-Key": "ca_..." }
    }
  }
}
```

Smoke-test the endpoint from a shell:

```sh
curl -sS -X POST https://codeadvisor.example.com/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H 'X-API-Key: ca_...' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

`/mcp` is a POST-only Streamable HTTP endpoint; `GET` and `DELETE` return `405` and there is no separate SSE endpoint. Clients that only support stdio servers can use a local HTTP-to-stdio bridge with the same header. The MCP server uses API-key headers rather than OAuth discovery, so it is intended for clients that support custom headers; ChatGPT web connectors that require OAuth are not supported out of the box.

Every call runs as the key owner using the same organization, team, repository, and review-policy checks as the web workspace. Read tools cover repositories, file listings and bounded line reads, Git and merge-request diffs, index statistics, symbol lookup, review runs and prior findings, issues, and synchronized GitLab merge requests. Write keys can also queue reviews, update issue lifecycle states, and post GitLab merge-request comments where the owner has reviewer or admin access. GitLab credentials, AI provider keys, API-key management, and workspace administration stay server-side and session-only.

Results are bounded and redacted with the same secret scanner used by reviews. Requests are limited to `CODEADVISOR_MCP_RATE_LIMIT` requests per minute per key (default `200`), and authenticated/denied API and MCP calls are recorded in `api_audit_logs`. Revoke keys from **Workspace settings → API keys** when they are no longer needed.

## GitLab integration (beta)

> **Beta:** GitLab.com and self-hosted GitLab workflows are covered by HTTP/Git fixtures in the test suite, but live end-to-end verification against authorized GitLab projects is still open. Please report issues with details about your GitLab host and version.

1. As a repository administrator, open **Integrations → GitLab connection**.
2. Enter `gitlab.com` or your own publicly reachable GitLab hostname/HTTPS origin, plus your project's numeric ID. Use the instance address only, without a project path.
3. Enter a token with `read_api` and `read_repository`. To post comments, also enter a separate `api` token that can write project discussions.
4. Choose **Connect GitLab** and copy the displayed webhook URL and secret.
5. In GitLab project **Settings → Webhooks**, paste both, and enable **Merge request events** and **Comments**.
6. In CodeAdvisor **Settings → Execution**, enable automatic AI review, automatic security scan, or both. Open or update an eligible MR to trigger them, or have a GitLab developer comment `@codeadvisor review` or `@codeadvisor scan` as the entire MR comment.
7. To publish results back, enable the **GitLab** destination and the desired options under **GitLab comments**. Enable **Dashboard** delivery to follow runs, issues, and discussions in CodeAdvisor.

Execution, GitLab comment, and delivery settings inherit independently from organization → team → repository. Each Settings page shows effective values and locks. To rotate credentials, use **Manage credentials**, then replace the webhook secret in GitLab with the newly displayed secret; the webhook URL does not change.

---

## Local development without Docker

Requirements:

- PHP 8.3+ with Laravel's standard extensions plus `pcntl`, `mbstring`, cURL enabled, and PDO SQLite or PostgreSQL
- Composer 2
- Node.js 22.12+
- Git 2.41+ with HTTPS support for hosted GitLab connections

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

For server-rendered landing page HTML, run `php artisan inertia:start-ssr` in a second terminal, or run `node bin/serve-web.mjs` to start both processes together. Open [localhost:8000](http://localhost:8000) for the landing page or [localhost:8000/workspace](http://localhost:8000/workspace) for the dashboard.

In separate terminals, run:

```sh
php artisan queue:work --timeout=240
php artisan schedule:work
```

The default `.env.example` uses SQLite for the dashboard and database queues. For a hosted workspace use PostgreSQL (Compose already does this): set `DB_CONNECTION=pgsql`, `POSTGRES_HOST`, `POSTGRES_PORT`, `POSTGRES_DB`, `POSTGRES_USER`, and `POSTGRES_PASSWORD`, then migrate. The standalone CLI always keeps its own history in local SQLite.

If a VPN returns synthetic addresses for public hosts, set `CODEADVISOR_DNS_OVER_HTTPS=true`; both IPv4 and IPv6 answers are still checked before connecting.

---

## Verification

```sh
composer test
npm run build
python3 -m unittest discover -s benchmarks
```

The [CodeRabbit benchmark](benchmarks/README.md) records current engine status separately from the archived v3 pilot, including pinned GitHub and GitLab snapshots, saved runs, and source-blind scores. Live GitLab.com and self-hosted GitLab verification remains open, and GitLab integration is therefore labelled beta.

CI (`.github/workflows/ci.yml`) runs the PHPUnit suite, the client/SSR production build, the React DOM compatibility test, and the benchmark tooling tests on every push and pull request. Releases publish a multi-arch image to GHCR and create a GitHub release from the tag.

## Security model

- **Tenant isolation:** organization/team/repository scope is derived from authenticated membership, configured integrations, or persisted job ownership and rechecked before execution, delivery, and result access.
- **GitLab credentials:** read and optional write tokens are separately scoped and encrypted at rest. Webhooks are signature-verified and mapped to a binding; commands require an authorized actor.
- **Outbound requests:** self-hosted GitLab and custom AI endpoints must be public HTTPS origins. Hostnames are resolved to a fresh set of public IP addresses, pinned for the request, TLS-verified, and restricted from redirects; managed Git transfers stay on the connected origin.
- **AI boundaries:** approved providers receive bounded, redacted context. Repository content and model output cannot select credentials, change permissions, or perform writes. Only citations to visible numbered head lines survive verification.
- **Scanner isolation:** scanners operate on a private temporary snapshot of changed text files, never execute repository code, receive a scrubbed environment, and run with time/output bounds.
- **Local state:** standalone CLI keeps runs and index history on-device. Managed tokens use scoped credentials and are stored in the OS credential store or supplied via environment.
- **API keys and MCP:** keys are hashed, expiring, user-owned, read/write-scoped, rate-limited per key, and rejected in query strings. MCP and `/api/v1` reuse repository access checks, redact secrets, and record audit logs. Key and integration administration remains session-only.
- **HTTP hardening:** responses include a Content Security Policy, HSTS when served over HTTPS, frame denial, MIME nosniff, referrer and permissions policies. Session cookies are `HttpOnly`, `SameSite=Lax`, and automatically `Secure` on HTTPS deployments. `X-Powered-By` is removed.

## Contributing

Contributions are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md) for development setup, checks, and pull request guidelines. Report security issues privately following [SECURITY.md](SECURITY.md), and follow the [Code of Conduct](CODE_OF_CONDUCT.md).

## License

[MIT](LICENSE)
