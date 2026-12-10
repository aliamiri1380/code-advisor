# Repository-wide review

The standard review should investigate every eligible text diff, including late hunks and deletions, against the repository at the pinned head. Depth controls the evidence available per request. Coverage, evidence validation, and measured accuracy are separate.

1. Reproduce the failure with a large diff and a contract in another directory. Split the diff at hunk and line boundaries, preserve coordinates, and retrieve callers/tests/contracts for each batch. Assert that the tail is reviewed and that every request fits the selected depth.
2. Check candidate findings against the supplied head evidence, then make a separate model call with the causal diff and targeted references. Deduplicate accepted candidates and preserve successful batches if another fails. Assert partial coverage and summed usage on failure, plus rejection of unsupported evidence.
3. Wire the shared engine through the dashboard, GitLab, and both CLI modes. Keep per-run deadlines and request limits, permission rechecks, result compatibility, explicit sync, and independent scanners. Verify the PHP suite on SQLite and PostgreSQL and build the dashboard.
4. Measure coverage on the pinned dashboard snapshot and rerun the pinned public benchmark. Keep the old results reproducible; only claim quality changes supported by source-blind adjudication of the new candidates.

## Verification

- The shared-engine and integration suites passed on SQLite and PostgreSQL (30 tests, 627 assertions each), and the dashboard production build passed. The five Python tests passed, and the archived source-blind scores reproduced byte-for-byte.
- On dashboard snapshot `01a25efa-7d73-7f26-898f-3cdaeb09dc69`, the Standard coverage probe processed 19 of 19 changed files across seven batches, up from four files in the original run. The index covered 767 of 810 files. Retrieval supplied 21 related paths, including nine permission-related paths and two migrations or schema paths.
- A separate replay with the configured `openai/gpt-6.2-sol` provider also processed all seven diff batches. The provider returned an error during verification, leaving two candidates unverified and no confirmed findings. The run was partial.
- The new local-model benchmark was interrupted after the laptop overheated. The pinned inputs and archived scores are available; the new engine has no adjudicated accuracy score. Live GitLab.com and self-hosted trigger and publication checks still require authorized projects and a reachable webhook.
