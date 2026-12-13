# CodeRabbit benchmark

## Current engine status

The published scores below are for **CodeAdvisor engine v3, index v3, and Qwen2.5-Coder 3B**. [Engine v12](../packages/review/src/ReviewEngine.php) adds second-hop caller retrieval and optional Gitleaks, Semgrep, OSV, Trivy, and Checkov integration, but has no adjudicated accuracy score yet.

With a scripted reviewer, v9 covered all diff batches on all four development changes at both Standard and Deep. Documenso #1141 went from **24/41 files** at Standard and **36/41** at Deep on v8 to **41/41** at both depths. Standard finished all 34 batches across four slices; Deep finished all 18 across two. The scripted reviewer returned a final answer for each batch without asking for more context or proposing findings. This measures diff coverage only.

The quality target is to at least match CodeRabbit on **actionable precision and distinct-issue recall** on the same pinned, repository-disjoint held-out changes, with critical and high-severity misses reported separately. Use the development cases to diagnose missed diffs, missing source context, discovery misses, and verification rejections. Freeze the engine and model settings before held-out scoring, and use fresh source-blind adjudication for new findings. The pilot's single held-out change is too small for a general parity claim.

## Archived pilot: engine v3

On December 9–10, 2026, CodeAdvisor v3 reviewed five pinned changes across four repositories. The selected CodeRabbit reviews contained **39 archived candidates** (38 inline, one outside the diff). Source-blind automated reviewers judged 19 actionable. CodeAdvisor v3 accepted **zero findings**, and its AI coverage was partial on four cases.

| Case and actual CodeRabbit review | Split | Diff: files / added / removed | CodeRabbit candidates | CodeAdvisor findings | AI / scanner coverage | CodeAdvisor elapsed | Model tokens in / out |
| --- | --- | ---: | ---: | ---: | --- | ---: | ---: |
| [Documenso #674](https://github.com/documenso/documenso/pull/674#pullrequestreview-1781167941) | Development | 24 / 1,328 / 6 | 19 | 0 | Partial / partial | 2,204 ms | 2,732 / 28 |
| [Documenso #1141](https://github.com/documenso/documenso/pull/1141#pullrequestreview-2068369351) | Development | 41 / 3,005 / 581 | 14 | 0 | Partial / complete | 23,554 ms | 2,757 / 1,100 |
| [Smatchet #2635](https://github.com/alexandrosk0/Smatchet/pull/2635#pullrequestreview-6211152281) | Development | 4 / 1,056 / 53 | 4 | 0 | Partial / partial | 13,450 ms | 2,675 / 527 |
| [Civitas Core !903](https://gitlab.com/civitas-connect/civitas-core/civitas-core-v2/civitas-core-platform/-/merge_requests/903#note_3943273257) | Development | 21 / 716 / 198 | 1 | 0 | Partial / complete | 16,489 ms | 2,552 / 524 |
| [Wayfare #998](https://github.com/Wayfare-labs/wayfare/pull/998#pullrequestreview-6130528720) | Held-out | 3 / 57 / 5 | 1 | 0 | Complete / complete | 14,498 ms | 2,689 / 429 |

## Source-blind scores

Four separate automated reviewers, one per repository, inspected the pinned diffs and code before judging the anonymized candidates. They received no tool labels or review-thread links. The [saved verdicts](adjudication/automated-verdicts.json) record 63 reference issues, including issues neither tool reported. The [scorer output](adjudication/automated-scores.json) includes severity breakdowns and the IDs of the high-severity misses.

| Split | Tool | Actionable precision | Distinct-issue recall | Non-actionable | Duplicates | Critical/high missed | Recovered issues requiring unchanged code |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| All | CodeRabbit | 48.7% (19/39) | 30.2% (19/63) | 20 | 0 | 6 | 9/43 |
| All | CodeAdvisor | — | 0% (0/63) | 0 | 0 | 7 | 0/43 |
| Development | CodeRabbit | 47.4% (18/38) | 30.0% (18/60) | 20 | 0 | 6 | 8/41 |
| Development | CodeAdvisor | — | 0% (0/60) | 0 | 0 | 6 | 0/41 |
| Held-out | CodeRabbit | 100% (1/1) | 33.3% (1/3) | 0 | 0 | 0 | 1/2 |
| Held-out | CodeAdvisor | — | 0% (0/3) | 0 | 0 | 1 | 0/2 |

CodeAdvisor’s precision is undefined because it emitted no findings. CodeRabbit detected one high-, six medium-, and twelve low-severity issues. Its nine actionable findings that cited unchanged code each recovered a distinct issue. On GitLab’s Civitas Core !903, its sole archived candidate was actionable and covered one of six reference issues.

These scores reflect static automated adjudication. There was one reviewer per case, no runtime validation of the reference issues, and just one held-out change. Recall is relative to the issues the reviewers identified in this pilot.

## Inputs and measurements

- [`cases.json`](cases.json) pins the comparison base, reviewed head, historical cutoff, Git patch SHA-256, baseline review ID, and model configuration. [`fixtures/`](fixtures/) contains the normalized public review entries; [`results/`](results/) contains the saved shared-engine outputs. The intake includes the pinned reviews' inline findings and the explicitly anchored outside-diff finding in Wayfare. Walkthroughs, replies, and unselected review-body sections are excluded.
- The worker and CLI's PHP engine ran AI and the `credentials` and `transport` scanners against each exact Git snapshot. Each run used a cold, in-memory SQLite index, a 12,000-token conservative input budget, a 2,000-token completion cap, and empty review history. The selected baseline reviews and later changes were never supplied as history or model inputs. Two changes concern CodeRabbit-related automation, and the held-out split is repository-disjoint but contains only one change.
- The partial AI runs included patch excerpts for 4 of 24, 4 of 41, 2 of 4, and 3 of 21 changed files, in table order. Some of those excerpts were shortened. All five runs included unchanged references from the exact snapshot.
- Inference used Qwen2.5-Coder 3B Instruct Q4_K_M and llama.cpp b13101 on an Apple M3 Pro (18 GB). Elapsed time covers shared-engine execution and excludes downloads and model startup. The saved results include retrieval times and call times; the provider billed no API fees for local inference. Hardware and electricity costs were not measured. The comparison matches Git snapshots. The archives do not disclose CodeRabbit’s model, full review context, processing time, token counts, or per-review cost.
- The [Civitas archive](archives/civitas-core-903/) contains GitLab diff version `2070954204`, the inline note, and its [CodeRabbit status note](https://gitlab.com/civitas-connect/civitas-core/civitas-core-v2/civitas-core-platform/-/merge_requests/903#note_3943273428). Both notes came from the same project bot account. The status note identifies CodeRabbit, records one actionable comment, and names the reviewed base and head. The inline note’s original base, start, and head match the archived diff version, and its original line is an addition in that pinned patch.

### Prior-issue replay

We also replayed Smatchet #2635 with two [earlier issues](history/smatchet-2635.json) summarized from the pinned base tree: the [December 5 postmortem](https://github.com/alexandrosk0/Smatchet/blob/99bf78e82ad375c588268b9fda4a42cc5e86fb51/docs/self-improvement/postmortems.md) and the [August 18 review-quota report](https://github.com/alexandrosk0/Smatchet/blob/99bf78e82ad375c588268b9fda4a42cc5e86fb51/docs/self-improvement/categories/process/2026-08-18-cr-rate-limit-pause-classifies-whole-pr-not-unreviewed-delta.md). Both documents were present by December 5 at 20:40:34 UTC, before the December 6 baseline review. Neither input uses comments from the selected CodeRabbit review or later fixes.

The [saved replay](replays/smatchet-2635-with-history.json) retrieved both entries and stayed within the 12,000-token limit. It used 2,826 input tokens and 706 output tokens, took 20,495 ms, and accepted zero findings with partial AI and scanner coverage. The replay measures history retrieval; the primary comparison and adjudication packet use the five no-history runs in the table.

## Reproduce

The saved files are enough to regenerate the adjudication packet. To regenerate the normalized fixtures, use Git 2.41+ and Python 3.10+. For each GitHub case, download the API responses below to `$archive_dir`, substituting the `change`, `review`, `base`, and `head` from `cases.json`.

| API request under `https://api.github.com/repos/<repository>` | Archive filename |
| --- | --- |
| `/pulls/<change>/reviews/<review>` | `<change>-<review>.json` |
| `/pulls/<change>/comments?per_page=100` | `<change>-comments.json` |
| `/compare/<base>...<head>` | `<change>-compare.json` |

For GitLab, copy the saved [`civitas-core-903`](archives/civitas-core-903/) archive to `$archive_dir`. To re-archive from GitLab, open the [pinned Changes page](https://gitlab.com/civitas-connect/civitas-core/civitas-core-v2/civitas-core-platform/-/merge_requests/903/diffs?diff_id=2070954204) and save the matching object from `versions.source_versions` in the page’s `data-app-data` as `civitas-core-903/version.json`. Save the public `discussions.json` responses under the MR URL, combining their pages into `civitas-core-903/discussions.json`. The importer also accepts GitLab API responses with `*_commit_sha` version fields. If GitLab has remapped a note after a push, the importer uses the thread’s `original_position`.

Initialize one bare clone under `$clone_dir` per repository (`documenso.git`, `smatchet.git`, `civitas-core-platform.git`, `wayfare.git`). Set `$git_url` to the repository’s HTTPS Git URL and fetch the exact manifest commits, using the reviewed head even if the current change has moved:

```sh
git -C "$clone" fetch --no-tags --depth=1 "$git_url" \
    "${base}:refs/heads/${change}-base" "${head}:refs/heads/${change}-head"
```

For GitLab also fetch `${start}:refs/heads/${change}-start`. The replay compares the archived base and head; the start SHA identifies the GitLab diff version.

After fetching all cases:

```sh
python3 benchmarks/benchmark.py normalize "$archive_dir" "$clone_dir" "$fixture_dir"
diff -r benchmarks/fixtures "$fixture_dir"
```

For new comparisons, configure an authorized OpenAI-compatible benchmark endpoint and a fixed model revision using `CODEADVISOR_AI_BASE_URL`, `CODEADVISOR_AI_MODEL`, and `CODEADVISOR_AI_KEY`. Record the engine commit and keep the endpoint, model, and context budget fixed across the comparison. Save new runs outside `benchmarks/results/`, which contains the v3 runs used to reproduce the archived scores. The PHP runner requires Composer dependencies and PDO SQLite and records the model settings with the result.

To rerun using the pilot model, use the [pinned GGUF revision](https://huggingface.co/Qwen/Qwen2.5-Coder-3B-Instruct-GGUF/tree/f74adce6aa16316c625447af059dbebe4983757c), verify its SHA-256 against the manifest, and serve it through the named llama.cpp build:

```sh
llama-server --host 127.0.0.1 --port 18163 -m "$gguf" -c 16384 -np 1 \
    --alias qwen2.5-coder-3b-instruct-q4_k_m
```

```sh
export CODEADVISOR_AI_BASE_URL=http://127.0.0.1:18163/v1
export CODEADVISOR_AI_MODEL=qwen2.5-coder-3b-instruct-q4_k_m
export CODEADVISOR_AI_KEY=local-benchmark
mkdir -p "$run_dir"
php benchmarks/run.php "$clone" "$base" "$head" 12000 > "$run_dir/$case.json"
```

For the Smatchet replay, use that case's same clone and refs and supply the archived history as the last argument:

```sh
php benchmarks/run.php "$clone" "$base" "$head" 12000 \
    benchmarks/history/smatchet-2635.json > "$run_dir/smatchet-2635-with-history.json"
```

Use `normalize --manifest` to supply a different case list. For GitLab, record the HTTPS `origin`, project path, MR IID (`change`), diff `version`, author username (`reviewer`), anchor note ID (`review`), and selected diff note IDs (`notes`). Each selected note must match the author and all three refs of the archived diff version.

## Blind adjudication

This command prepares the archived v3 packet. For development, use `prepare --split development` and pass the new run directory in place of `benchmarks/results`; no held-out run is needed. Use `--split held-out` only after freezing the engine and model settings. Packet preparation checks pinned refs, rejects mixed run settings, and keeps history replays out of the primary comparison.

```sh
umask 077
keyed_dir=$(mktemp -d)
packet_dir=$(mktemp -d)
python3 benchmarks/benchmark.py prepare benchmarks/fixtures benchmarks/results "$keyed_dir"
cp "$keyed_dir/packet.json" "$keyed_dir/verdicts-template.json" "$packet_dir/"
```

Give reviewers `packet.json` and `verdicts-template.json`. Keep `key.json` and the labeled fixtures and runs separate from the packet. Reviewers should inspect the pinned changes before looking at any candidate. Record distinct issues introduced, exposed, or worsened by the change, including issues neither tool detected. Give each reference issue a severity based on impact, pinned code evidence, and whether unchanged code is necessary to establish it. Use human review or verified fixes as corroboration where available. Record every case inspected and give each candidate a reasoned verdict, linking it to a reference issue if actionable. Multiple reports of the same underlying problem should use the same issue ID for that case.

After receiving the completed verdicts, run:

```sh
python3 benchmarks/benchmark.py score "$keyed_dir/key.json" reviewed-verdicts.json
```

The scorer requires a verdict for every candidate and confirmation that every case was inspected. Generate a new packet and verdicts for a new set of runs; the saved verdicts apply to the archived v3 packet. The scorer reports actionable precision, distinct-issue recall, duplicate and non-actionable findings, critical/high misses, and unchanged-code evidence separately for development and held-out cases. A metric with no denominator is `null`.

To reproduce the saved automated scores using the default packet seed:

```sh
python3 benchmarks/benchmark.py score "$keyed_dir/key.json" \
    benchmarks/adjudication/automated-verdicts.json > "$keyed_dir/automated-scores.json"
diff -u benchmarks/adjudication/automated-scores.json "$keyed_dir/automated-scores.json"
```
