# v12 / GPT-6.2 Sol adjudication notes

The five pinned changes, 63 reference issues, and 39 archived CodeRabbit candidates are the
same inputs as the v3 pilot. The 63 issues were frozen before this run. The 25 new CodeAdvisor
findings were verified against the pinned head snapshots and then matched to those issues.

Each decision below records the checked location. A finding that reports a real defect with no
frozen issue is recorded as actionable only in the prose; the frozen gold set is left unchanged,
so the harness counts it as an unmatched (non-recall) finding.

## Mapped findings

| Case | Finding | Reference issue | Verification |
| --- | --- | --- | --- |
| documenso-674 | 1 upload does not authenticate | `674-upload-authorization` | `createDocument` presigns without `checkUserFromToken`; other handlers call it |
| documenso-674 | 2 stored digest is the credential | `674-token-storage` | `createApiToken` stores the digest it returns; `checkUserFromToken` compares it directly |
| documenso-674 | 3 token lookup returns credential | `674-token-storage` | duplicate: `getTokenById` returns the full row |
| documenso-674 | 4 FK blocks user deletion | `674-user-deletion-restricted` | migration uses `ON DELETE RESTRICT`; `deleteUser` does not remove tokens |
| documenso-674 | 5 Date vs JSON string | `674-document-response-dates` | response schema uses `z.date()`; the Next JSON route serialises strings |
| documenso-1141 | 2 insertion uses customText | `1141-singleplayer-signature-preview` | `SIGNATURE` insertion reads `customText`; PDF submission uses `signer.signature` |
| documenso-1141 | 3 new types marked inserted | `1141-singleplayer-advanced-values` | number/radio/checkbox/dropdown insertion copies `customText` |
| documenso-1141 | 4 partial metadata ignored | `1141-advanced-settings-hydration` | hydration requires all six keys |
| documenso-1141 | 5 dropdown has no choices | `1141-dropdown-free-text` | free-text input, no option list |
| documenso-1141 | 6 checkbox first click empty | `1141-checkbox-empty-insertion` | callback submits the pre-update state |
| documenso-1141 | 7 nonnumeric number input | `1141-number-format-and-validation` | save enabled for any nonempty text |
| documenso-1141 | 8 template edit loses metadata | `1141-edit-existing-fields` | existing fields initialise without `fieldMeta` |
| documenso-1141 | 9 reopened settings revert | `1141-advanced-settings-hydration` | duplicate root: fetched metadata replaces pending state |
| documenso-1141 | 10 format selection not saved | `1141-number-format-and-validation` | duplicate: dropdown never writes `fieldState.format` |
| documenso-1141 | 11 number labelled Radio | `1141-signing-field-labels` | fallback label is Radio |
| documenso-1141 | 12 signature hit area | `1141-singleplayer-signature-hit-area` | comma expression keeps only the font class |
| civitas-core-903 | 2 MR-specific POM version | `issue-005` | default is `1.0.2-MR-903-SNAPSHOT`; branch pipelines do not override it |
| smatchet-2635 | 1 path-alias collision | `smatchet-2635-thread-path-aliases` | raw and encoded keys match one thread twice |
| smatchet-2635 | 2 docs contradict rules | `smatchet-2635-documented-heading-verdict` | checklist expects a clean pass the rules reject |
| wayfare-998 | 1 unclosed parenthesis | `wayfare-998-02` | match ends at digits, no closing parenthesis |
| wayfare-998 | 2 stale verdict clears new head | `wayfare-998-01` | fallback issue comments are not commit-scoped |

## Rejected

- **documenso-1141 #1 (missing enum values)** — false positive. `NUMBER`, `RADIO`, `CHECKBOX`,
  and `DROPDOWN` are added by the earlier migration
  `20240503072448_add_more_field_types/migration.sql`; the cited migration only adds `fieldMeta`.
- **documenso-674 #7 (undeclared 500)** — real contract gap but a low-value completeness nit;
  clients still receive the runtime 500. Not counted as actionable.
- **civitas-core-903 #1 (NamedApi constructor)** — the record is internal to the config-adapter
  modules and every constructor call in the pinned snapshot is updated by the MR. No external
  consumer is evidenced, so this is not a merge-blocking defect.

## Actionable, outside the frozen gold set

- **documenso-674 #6 (default upload content type)** — `CreateDocumentMutationSchema` defaults
  `contentType` to `"PDF"`, which the handler forwards as the S3 `ContentType`. Objects are stored
  with an invalid media type. Verified at `packages/trpc/api-contract/schema.ts:46-48` and
  `apps/web/src/pages/api/v1/[...ts-rest].tsx:114-126`. It is excluded from the 63-issue recall so
  the frozen comparison stays unchanged, and the harness therefore counts it as unmatched.
