# Security Policy

## Supported versions

Security fixes are applied to the latest `1.x` release and the `main` branch.

| Version | Supported |
| --- | --- |
| `1.x` | Yes |
| `< 1.0` | No |

## Reporting a vulnerability

Please report suspected vulnerabilities privately through GitHub's private vulnerability reporting:

**https://github.com/aliamiri1380/code-advisor/security/advisories/new**

Do not open a public issue, discussion, or pull request for a security problem. Include:

- the affected version or commit,
- the component and configuration involved,
- steps to reproduce or a proof of concept,
- the impact you believe it has,
- any suggested fix or mitigation.

We will acknowledge your report as soon as possible, usually within three business days, and work with you on validation and disclosure. Please give us a reasonable window to release a fix before publishing details.

## Scope

CodeAdvisor processes repository code, GitLab tokens, AI provider keys, API keys, and review results. Reports about authentication or authorization bypasses, tenant isolation, credential leakage, command or template injection, unsafe outbound requests, secret redaction failures, scanner sandbox escapes, or supply-chain issues in the build are in scope.

The following are generally out of scope:

- vulnerabilities that require a compromised administrator account or server,
- missing hardening headers or configuration on a deployment you do not control,
- dependency advisories without a practical exploit path in CodeAdvisor,
- social engineering and denial-of-service against a third-party service.

## Deployment hardening

If you self-host CodeAdvisor, review the [public server checklist](README.md#public-server-checklist). In particular:

- set `APP_URL` (and `ASSET_URL` when used) to your public HTTPS origin,
- set a strong `POSTGRES_PASSWORD` and manage `APP_KEY` as a secret,
- keep `APP_DEBUG=false` and `CODEADVISOR_ALLOW_SHARED_AI=false` unless you intend to share server-side AI credentials,
- terminate TLS at a trusted reverse proxy and keep the app bound to `127.0.0.1`,
- restrict access to the server, Docker socket, and `.env` file,
- keep scanner versions, base images, and dependencies up to date.

CodeAdvisor sends standard security headers (including HSTS over HTTPS and a Content Security Policy), uses secure session cookies when `APP_URL` uses HTTPS, and removes `X-Powered-By` from responses.
