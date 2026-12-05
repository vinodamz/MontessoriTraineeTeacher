# Phase 5 Admissions local QA

Candidate branch: `codex/calm-classroom-phase-5-admissions`. Baseline: Students `90e6123`, archived at `/workspace/scratch/mtt-phase5-students` and served on port 3001. Candidate remains on port 3000. Synthetic CRM users and families cover teacher/non-teaching roles, all 13 configured stages, campaigns/sources, owners, follow-ups, enrolled/lost records, and separate raw leads. Contacts are null; no outbound call/message actions are exercised.

Status: all planned local checks passed; no open product defects or running mutations. Exact-head remote CI is the remaining release gate.

Screenshots referenced below remain in the originating chat workspace at
`/workspace/scratch/mtt-phase5-admissions-e2e/`; they are not exported in this
publication while image-export permission is pending. Structured results and
sanitized validation summaries are included.

## Completed independent checks

- Full configured suite passes, including PHP syntax, deployment safety, existing authentication/workspace/class attendance/bot/search tests, dedicated assessment database regressions, materials autosave ordering, and student overview tests. Additional checks pass for MariaDB native prepares and workspace E2E. CRM board JavaScript syntax passes. See the sanitized command/result summary in `ci.log`; detailed fixture output remains in the private scratch workspace.
- 55 HTTP assertions pass: baseline/candidate board and Lead list filter parity, CRM teacher/non-teaching access, forbidden counterparts, permitted team scope, and safe rejection of invalid stage, missing Lost reason, unknown family, invalid CSRF, and forbidden writes. Rejected writes leave family and audit checksums unchanged. Owner chips remain filters within the existing shared CRM scope, not additional authorization boundaries. See `http.json`.
- 18 integration API audit assertions pass. All four routes (`attention.php`, `dedupe.php`, `dedupe_all.php`, `lead_summary.php`) require a nonempty valid X-Lead-Secret; an administrator session does not substitute. Anonymous, administrator-session and wrong-header requests return 401. An ephemeral local valid header permits the read-only attention feed, dedupe report in dry-run mode, and required-input validation responses for empty dedupe/summary requests. No valid mutation arguments, acknowledgement or apply request was sent. CRM table checksums stay unchanged and the original local setting/value timestamp is restored. Sanitized evidence contains no secret values. See `api-auth-audit.json`.
- Fresh-context public chart-CDN blocking reproduces an unavailable Chart runtime on the baseline. The candidate loads local Chart.js 4.4.3 with HTTP 200 and four initialized, painted canvases with positive dimensions and no runtime errors. See `supplemental-network-nojs.json` and paired dashboard screenshots.
- Actual JavaScript-disabled Chromium native GET forms work: Lead filters isolate the expected synthetic record, and board search without an explicit owner expands to the team while preserving existing search semantics. See the same supplemental JSON and `nojs-*.png`.

## Final browser checks

- Paired matrices each contain 32 cells: 20 permitted views and 12 expected 403s across admin, CRM teacher/non-teaching, and denied counterparts at 390/1366px. Allowed views have no horizontal document overflow, PHP diagnostics or unexpected console errors. See `before.json`, `after.json`, and `browser-signoff.json`.
- 21 browser workflow groups pass: native board owner/search and Lead filters, stage picker with immediate source/target counts and reload counts, Lost reason persistence, Cancel/Escape/repeated-dialog cleanup, Tab trapping/focus restore, owner reassignment, native cold-lead creation/detail/search, and chart runtime/month controls. See `flows.json`.
- One additional trusted mouse-drag group passes in an isolated Chromium process: real pointer movement triggers the actual multipart POST, server acknowledgement is captured, reload preserves the destination stage, displayed counts match card counts, and no duplicate card remains. See `trusted-drag.json` and `drag-before-1366.png` / `drag-after-1366.png`.
- One additional actual funnel-bar mouse click passes: observed Chart metadata supplies the native click coordinate and the browser navigates to `/crm/index.php#col-new`. See `chart-click.json`. All four charts are instantiated.
- 18 embedded views pass with the simulated native channel: correct readiness/identity, hidden navigation, preserved offsets and no document overflow/errors. See `embedded.json`.
- Six final Lead list captures were refreshed after the scoped wrapping correction. Desktop Open/stage labels fit on one line; phone layouts remain within 390px. See `leads-refreshed.json` and `after-{admin,crm-teacher,crm-support}-leads-{390,1366}.png`. These six are a subset of the matrix, not additional unique views.

## Baseline defects and verification

The original Lost dialog retained an Escape listener after Cancel/backdrop removal and could throw when Escape was pressed afterward. The candidate cleans up listeners, makes closure idempotent and restores keyboard focus. The original stage-picker count refresh also preceded the DOM card move; candidate refreshes counts after moving and reloads the same filtered URL for authoritative totals. The baseline Cancel→Escape NotFoundError is reproduced in `baseline-lost-cleanup.json` using an explicit window.error listener (gstack’s console buffer alone does not record uncaught page errors). Candidate lifecycle, repeated closure, keyboard focus and immediate/reloaded column counts all pass in `flows.json`.

## Limits

Coverage is scoped to the changed admissions board/list/dashboard and their meaningful workflows and permission boundaries. Normal UI testing uses gstack; isolated Playwright contexts supplement capabilities gstack does not expose (CDN blocking, JavaScript-disabled pages and trusted drag). Embedded native-channel behavior is simulated in Chromium, not a physical device. Local PHP is 8.3; the committed head must pass the configured GitHub PHP 8.1 workflow before phase completion.

## Harness and fixture notes

The first drag attempt physically succeeded but a URL-encoded response matcher did not recognize multipart FormData. A reverse drag restored the fixture, and the next harness revision captured the real response before the immediate reload discarded the browser response body. The final trusted drag and chart run passes; no product change was needed for these harness corrections. Final synthetic state includes family2 Lost/distance, family3 Intro sent, family4 reassigned to support13, and newly created cold lead18. No contact details or outbound messaging were used.
