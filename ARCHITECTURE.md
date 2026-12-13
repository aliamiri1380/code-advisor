# CodeAdvisor architecture

CodeAdvisor reviews GitLab merge requests and local Git changes with one engine. It preserves repository knowledge across commits and MRs, and gives organizations control over where findings appear. GitLab, the web dashboard, and the CLI are core interfaces for the same review system.

## Application structure

- **Laravel backend.** One modular monolith owns authentication, organizations and repositories, policy resolution, GitLab intake, review orchestration, issue history, and delivery. Laravel serves the API and the **Preact dashboard**, built with Vite. Web requests and background jobs run from the same application and release.
- **Shared PHP review package.** Composer loads the same package into Laravel and the `codeadvisor` executable. The package prepares snapshots and context, applies review policy, runs AI and scanner stages, normalizes findings, and matches issue evidence. Laravel and the CLI supply their Git access, storage, and credentials. The engine returns a structured result that contains no publishing instructions.
- **Platform storage.** PostgreSQL holds platform data, index metadata and search, and Laravel's durable database queue. Git mirrors cache source snapshots. The standalone CLI reads the current clone and keeps its incremental index, runs, and issue history in a local SQLite database. PostgreSQL serves multi-user transactions, search, and work scheduling in one system.

Running the engine exclusively behind the API would make standalone reviews depend on a server. Separate engines would let policy, context selection, and findings drift. A shared package keeps them aligned and lets the CLI run locally. The database queue and indexes are the starting point; changes to infrastructure require measured latency, throughput, or retrieval-quality evidence.

```text
GitLab webhooks / commands ─┐
                           ├─ Laravel orchestration ──┬─ shared PHP review engine
Preact: branch / commit ───┘                          │
CLI: local Git snapshot ──────────────────────────────┘

Result + issue observations → GitLab discussions | Preact dashboard | CLI terminal
```

## Review entry points

| Entry point | Behavior |
| --- | --- |
| GitLab MR | Verified MR open, reopen, and update events evaluate eligibility and schedule each enabled automatic stage for the exact base and head. Authorized `@codeadvisor review` and `@codeadvisor scan` notes request manual stages. GitLab.com and publicly reachable self-hosted instances use the same integration. |
| Web dashboard | Authorized users can review or scan a branch or commit against the target branch’s merge base when server-side source is available, and see results delivered from MR, dashboard, and CLI runs. A dashboard review needs no MR or GitLab write permission. |
| Local CLI | `codeadvisor review` compares the committed `HEAD` with the merge base of the configured target branch. `--target` selects a branch, `--commit` selects another committed head, and `--worktree` explicitly selects local uncommitted changes. `--security` adds the security stage. No MR is required. |

The CLI can run standalone with local Git, a configured model provider, and local storage. A managed CLI binds to an authorized repository in CodeAdvisor, uses its effective policy and permitted models, and can retrieve authorized history and decisions. `--sync` opts a run into upload of its result and commit metadata when dashboard delivery is allowed; the repository can have a CodeAdvisor record without a GitLab binding. Reports for unpushed commits may be displayed with CLI provenance and unverified commit status. They cannot by themselves establish a verified fix or regression in platform history. Sync uses a stable client run ID so retries do not create duplicates.

Local configuration contains non-secret settings such as the target branch and provider choice. Interactive credentials go in the OS credential store; noninteractive runs can use environment-injected secrets. Managed clients use scoped CodeAdvisor tokens, and organization provider secrets stay server-side. An existing managed binding cannot fall back to standalone behavior to bypass a disabled CLI policy.

## Organizations, permissions, and policy

An organization owns teams and repositories. A repository can have one owning team or inherit directly from the organization if unassigned. For example, the Frontend team can own the frontend repository while the Backend team owns the API and services repositories. Each repository has its own settings, review and security history, issue records, policies, authorized LLM overrides, and statistics. The dashboard navigates organization → team → repository → MR, commit review, or issue.

Resolve settings field by field: **product defaults → organization → owning team → repository**. An unset field inherits; explicit `false` disables that capability at the applicable scope. Authorized administrators can lock fields and restrict allowed providers, models, and data access. Descendant settings cannot broaden a locked rule. Show effective values and where they came from.

| Policy area | Independent controls |
| --- | --- |
| Execution | Automatic AI reviews, automatic security scans, every-MR coverage versus selected MRs, review depth, cadence, and permission to run local CLI reviews. Disabling an automatic stage leaves authorized manual requests available. |
| GitLab comments | AI findings, scanner findings, summary comments, and inline comments. These control publication only. |
| Destinations | GitLab, dashboard, and CLI each have their own switch. Optional CLI-to-dashboard sync requires an explicit request as well as the dashboard destination. |
| Review and model policy | Repository conventions and rules, scanner selection, context and model budgets, and permitted provider/model overrides. |

Every-MR coverage makes all eligible MRs reviewable; selected coverage uses configured filters such as target branches or labels. Cadence controls when to run on eligible updates, and depth controls how much investigation to perform. The default for newly connected repositories is to run both configured stages on each eligible MR snapshot, with dashboard and CLI delivery enabled and GitLab publication opt-in. Standalone CLI defaults to terminal delivery. Record effective policy and versions with each run. Recheck permissions and applicable policy before execution, delivery, and result access so queued work does not bypass a later restriction.

Laravel derives tenant and repository scope from authenticated membership, configured integrations, or persisted job ownership. Organization, team, and repository roles govern connection, configuration, review, issue triage, and access to code and discussions. Tenant-scoped lookups and database constraints protect relationships, search, caches, jobs, and analytics. A GitLab binding is identified by tenant, normalized HTTPS origin, and project ID, since IDs can overlap across instances. Verify webhook secrets and map events to that binding; require commands from authorized actors. Use separately scoped read and optional comment-write credentials, encrypted at rest. Administrators enter the GitLab hostname in the dashboard. API requests and managed fetches pin a fresh set of public IP addresses to that hostname, verify TLS, and refuse redirects; managed Git transfers stay on the connected origin.

Workspace administrators configure one OpenAI, OpenAI-compatible, or Anthropic (Claude) key and model under **Workspace settings → AI providers**. The encrypted key stays on the server. For custom Chat Completions base URLs, the server pins a fresh set of public IP addresses for each request, verifies TLS, and refuses redirects. The selected model is available as the `default` profile wherever the effective policy permits it. Dashboard and GitLab jobs resolve the workspace provider at execution, and managed CLI AI calls resolve it after authorizing the scoped token. The engine uses Chat Completions or native Anthropic Messages, depending on the provider. Private installations may opt in to shared server profiles for workspaces without a key using `CODEADVISOR_ALLOW_SHARED_AI=true`; the public workflow requires no shared key or local configuration file.

## Review and delivery

1. **Pin the input.** Record repository, trigger, base and head SHAs (or local snapshot ID), optional MR, actor, requested stages, and policy revision. Resolve refs and GitLab diff coordinates against that snapshot. Coalesce repeated automatic events for the same review inputs; a manual rerun is separately identifiable.
2. **Build context and run stages.** Prepare the exact repository snapshot and retrieve relevant repository and issue history. Run AI review and deterministic security scanners as separate stages. The built-in scanners check changed text for credential patterns and insecure transport without running repository code. Optional Gitleaks, Semgrep, OSV, Trivy, and Checkov adapters run only when installed and selected, receive a private changed-file snapshot, and report per-tool coverage and failures. A failed or disabled stage has an explicit status; it is never represented as a clean scan.
3. **Persist the result.** Validate findings against evidence and link them to persistent issues. Record the stage outcomes, summary, severity, source, code references, new/known/resolved/reintroduced classification, and context and model versions. Persist delivery work with the result in the same database transaction. Expired or failed jobs can retry; unique work and delivery keys prevent duplicate records. Serialize issue updates per repository in short transactions, with expensive work outside the transaction.
4. **Deliver independently.** GitLab publication, dashboard visibility, and CLI display are separate outcomes. A failure in one does not prevent the others. Standalone runs use the same result format without a hosted job.

| Destination | Delivery rules |
| --- | --- |
| GitLab | Requires a bound MR, allowed write access, and a permitted comment format. The AI and security flags govern their respective finding content, including in a summary. The inline flag requires a valid diff position at the reviewed version. The summary flag allows a review-status summary, which can include findings from allowed categories, including findings outside the diff. Recheck the current MR version before placing inline comments, and reconcile previously posted notes on retry using stable delivery identifiers. |
| Dashboard | Displays every result delivered to it, regardless of entry point, along with permitted issues, evidence, and review history. It works with GitLab write access absent. |
| CLI | Prints findings in the terminal when enabled. An authorized managed client can also fetch a hosted result with `codeadvisor results <run-id>` when CLI delivery is enabled. This lets one hosted MR run reach any combination of the three destinations. |

All combinations are valid, including GitLab + CLI and no visible delivery. A run without an MR has no eligible GitLab target; syncing a CLI report never creates an MR or posts a comment. Platform runs retain canonical issue evidence for future authorized reviews independently of delivery. Destination flags govern external publication and user-facing results: dashboard-disabled runs do not surface through dashboard queries or analytics. Previously delivered history remains subject to access and retention rules. Standalone CLI-only runs keep their review history on the developer's machine.

## Repository-wide context and token budgets

The engine inventories the pinned Git tree and reuses lexical, declaration, concept, and relative-import artifacts by blob and index version. Search is repository-wide; each model request includes the diff batch and the selected source excerpts and review history that fit its budget.

- **Review the diff in batches.** Preserve old and new line numbers when splitting hunks. Cycle across files before continuing large patches. Depth sets the per-request input bound. An execution slice can make up to 12 discovery requests and 8 verification requests in groups of up to three, with a 175-second AI deadline. Compact runs one slice. Standard and Deep save completed work and enqueue the next slice in the same database transaction; CLI reviews continue inline. The worker rechecks access and the pinned review settings at each slice and records issues and delivery work when the run ends. Path, blob, and total diff limits still apply.
- **Trace related code.** Rank changes using exact-tree identifier and key search, lexical and concept similarity, relative imports and reverse imports, and related repository domains. Retrieve close to the relevant lines and include related callers, tests, data definitions, and API contracts where available. Other changed files are eligible when they are outside the current batch. Removed lines in the diff can lead to consumers that still exist at the pinned head.
- **Check evidence before reporting.** Require citations to visible, numbered head lines. A separate model request uses the original diff and candidate-specific excerpts to confirm candidates by number. Keep the original text of confirmed candidates. Results include files and diff batches reviewed, indexed files, references, remaining candidate checks, and usage across calls. If more than 50 AI findings are confirmed, report the limit and keep the highest-severity findings.
- **Protect review inputs.** Approved providers receive bounded, redacted context. Code, discussions, and model output are data. Only authorized settings supply policy. Model output cannot select credentials, change permissions, or perform writes.

## Persistent issues and repository memory

A **review run** records an attempt on a snapshot. An **issue** holds a durable repository-scoped ID. An **observation** connects an issue to a review, commit, location, source, and optional MR. A **lifecycle event** describes when and why the issue changed state, with evidence or an authorized actor. Store the issue's description, severity, sources (AI, scanner, human), first/latest observed commit and MR, current location, resolution history, and discussion and feedback links.

Match observations using scanner rules, normalized evidence and symbols, the affected code, and Git rename and lineage information. Line numbers are display coordinates. Maintain stable IDs as code moves. An ambiguous match remains separate or is presented for human linking or merging; merging preserves observations. Multiple sources or runs can attach to the same issue.

| Status | Meaning and transition |
| --- | --- |
| Open | Newly detected or still present. A recurring observation of an unresolved issue is classified as known. |
| Resolved | A verified fix on the applicable lineage or an authorized resolution with evidence. A missing finding in a review is insufficient. |
| Reintroduced | Evidence shows the same issue on a later snapshot after a fix on that lineage. Keep its issue ID and add a regression event. |
| Dismissed | An authorized reviewer dismissed the issue with a recorded reason. |
| Accepted risk | An authorized reviewer accepted the risk with a recorded reason. |
| Under investigation | An authorized reviewer is investigating the issue; subsequent observations remain attached. |

Acknowledgement is recorded as a feedback action and can accompany any status. Track observations on divergent branches and distinguish them from the default-branch state. An older job or pre-fix branch cannot overwrite a more recent verified resolution or be classified as a regression simply because the issue is still present there. Reconsider dismissal or risk acceptance only with material changed evidence or authorized action; retain the original decision and its rationale.

Backfill accessible GitLab discussions when connecting a repository, then sync thread changes incrementally and refresh current MR discussions before review. Keep thread history, positions, authorship, resolutions, and feedback, including on merged or closed MRs. Identify CodeAdvisor's own posts so they are not counted as human findings. Link human findings to issues or let authorized reviewers promote a thread into an issue. Capture approved architectural decisions and their sources as repository context. A resolved discussion is discussion metadata; code resolution follows the issue lifecycle rules above.

Each run retrieves relevant past issues, discussions, and decisions by symbol, path, relationships, and semantic similarity. Recheck unresolved issues and potential regressions against current code. Classify a known issue or already-discussed problem as such; require new evidence before reopening a resolved issue. Preserve issue and review records when an MR merges or closes.

## Dashboard and metrics

The Preact dashboard provides organization, team, and repository views with scoped filters, history and trends, and drill-down into MR and issue detail. Repository settings and issue triage (acknowledge, dismiss, accept risk, investigate, resolve, and view history) use permission-checked Laravel APIs.

- **Organization, team, and repository:** Show distinct total, unresolved, and resolved issues; introductions by MR; previously known and reintroduced issues; security vulnerabilities; severity; AI versus human detection with scanner and multi-source attribution; and repository-level review and scan history and trends. Headline totals count distinct issue IDs. Unresolved includes open, reintroduced, under-investigation, and accepted-risk issues, with accepted risk shown separately. Dismissed issues are shown separately. Trends use lifecycle events and observations at the selected time, with delivery and access rules applied.
- **MR detail:** Show review status, AI summary, security results and coverage, distinct total issues, new/known/resolved/reintroduced findings, related historical issues, and linked discussions and feedback. The same issue can be known in several MRs and still count once in repository health. MR detail and issue links remain available after merge or close.

## Release acceptance

All ten requirements need implementation evidence:

| # | Demonstration |
| --- | --- |
| 1 | Connect frontend and backend GitLab repositories in one organization, assign teams, and navigate to each repository. Exercise a self-hosted connection as well. |
| 2 | Set different AI and scanner policies in the two repositories, including inherited fields and explicit overrides. Verify MR updates and manual commands follow the effective policy. Save, rotate, and remove a workspace AI key, and verify queued and managed CLI reviews use the current permitted provider without exposing the credential. |
| 3 | Publish allowed AI findings to an MR; then run with GitLab publication off and verify the dashboard still gets results and there are no GitLab comment writes. Exercise independent security, inline, and summary flags. |
| 4 | Commit locally and run `codeadvisor review --target main`, then review a specified commit. Verify terminal output, optional security, and opt-in sync without creating an MR. |
| 5 | With comments permitted, exercise all eight combinations of the destination flags on MR-linked runs and verify independent delivery outcomes. Verify standalone CLI has no CodeAdvisor server or GitLab dependency. |
| 6 | Review an MR whose defect depends on an unchanged caller, API contract, migration, or test. Verify selection from the exact indexed tree and inspect the token budget. |
| 7 | Seed a past AI issue and a human GitLab thread, then show that a later review retrieves and uses both, including the prior decision or acknowledgement. |
| 8 | Observe one issue across several MRs and sources, verify a fix, then reproduce the issue on a later commit. Verify one issue ID, an accurate regression event, and correct aggregates. |
| 9 | Close and merge MRs and verify retained reports, discussions, and issue history remain accessible to authorized users. |
| 10 | Produce a reproducible benchmark report using actual CodeRabbit reviews of real changes and equivalent CodeAdvisor runs. |

Include negative cases for cross-tenant access, revoked permissions, duplicate webhooks and syncs, GitLab delivery failure with successful dashboard delivery, and a late run from a pre-fix branch.

### CodeRabbit benchmark

Use Python for development-time benchmark tooling: normalize archived review artifacts into reproducible fixtures and score exported findings against adjudicated issues. Run CodeAdvisor reviews through the shared PHP engine. The Python tooling runs separately from Laravel and the CLI.

Use public or explicitly authorized review threads. Pin the reviewed base and head, historical context cutoff, patch, actual CodeRabbit review, and model and policy settings for each CodeAdvisor run. For GitLab, also pin the diff version and start SHA and match the inline notes to their original diff refs. Evaluate the same review snapshots and keep baseline comments and later fixes out of CodeAdvisor's inputs. Include different repositories and change sizes, cross-file findings, security cases, and previously known issues; reserve a repository-disjoint held-out set.

The [pilot corpus](benchmarks/README.md) includes pinned GitHub PRs and an archived GitLab MR diff version with an actual CodeRabbit inline review.

Have reviewers judge findings blind to source and group them by underlying issue, using human review and confirmed fixes as evidence. Report actionable precision and recall against the adjudicated issues, severity and high-severity misses, duplicate noise, and evidence from unchanged files. Measure CodeAdvisor latency, tokens, and cost; compare baseline operational metrics only where observable. The benchmark is complete when the pinned cases, scoring method, and measured comparison are reproducible.
