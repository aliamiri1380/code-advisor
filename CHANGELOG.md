# Changelog

All notable changes to CodeAdvisor are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - 2026-12-27

Initial public release.

### Added

- Repository-aware AI code review for GitLab merge requests, dashboard branch/commit reviews, and local or managed CLI runs.
- Shared PHP review engine with repository indexing, caller/test/contract context, batched diffs, source verification, and resumable review depths.
- Built-in credential and transport security scanners plus Gitleaks, Semgrep, OSV-Scanner, Trivy, and Checkov adapters bundled in the Docker image.
- Persistent issue lifecycle with stable issue IDs, observations, evidence, known/resolved/reintroduced states, dismissals, accepted risk, and human discussion linking.
- Organizations, teams, repositories, role-based access, and inherited/locked review policy across execution, destinations, GitLab comments, and review/model settings.
- Independent delivery to GitLab, the dashboard, and the CLI with delivery-aware analytics.
- Bring-your-own AI provider support for OpenAI, OpenAI-compatible Chat Completions endpoints, and Anthropic Claude with encrypted workspace-scoped keys.
- Scoped, expiring user-owned API keys with audit logging and a configurable per-key rate limit.
- Stateless Streamable HTTP MCP server at `/mcp` and matching `/api/v1` JSON API, documented in `docs/openapi.yaml`.
- Self-hosted Docker Compose stack with the app, worker, scheduler, PostgreSQL 18, pre-cached Trivy database, and all scanners.
- Reproducible CodeRabbit benchmark tooling and archived runs with raw fixtures and scoring data.
- CI workflow for PHPUnit, frontend build, and benchmark tests; multi-arch GHCR image publishing on version tags.
- Community documentation: contributing guide, security policy, code of conduct, issue/PR templates, and OpenAPI specification.

### Security

- Added standard security response headers, HTTPS-only HSTS, a production Content Security Policy, secure session-cookie defaults for HTTPS deployments, and removal of the `X-Powered-By` header.
- Added SHA-256 verification for the native scanner binaries and signature verification for the Composer installer in the Docker build.
- Removed internal planning files, editor metadata, Python bytecode caches, and other repository artifacts from the public tree.

### Known limitations

- Live GitLab.com and self-hosted GitLab integration is provided as beta until verified end-to-end against authorized projects; fixture coverage is included in the test suite.
- The MCP server uses API-key headers rather than OAuth discovery, so use it with clients that support custom headers.
- The benchmark covers a small set of archived public changes and is not a general parity claim.
