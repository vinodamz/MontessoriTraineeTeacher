# Phase 5 Tasks validation summary

Candidate: `codex/calm-classroom-phase-5-tasks`. Baseline: Money `9a8a0781`.

This publication-safe report contains commands, counts, outcomes and limitations only. Raw result payloads, synthetic fixtures and screenshots remain private.

## Independent validation

- The configured regression suite passes, plus native MariaDB and workspace E2E checks. Commands and safe assertion counts appear in `ci-summary.log`.
- Forty-five HTTP access, filter and negative-action checks pass. Task-enabled users retain existing team-wide viewing/editing access. Module-denied, invalid-CSRF and invalid move requests preserve six task tables after recurrence warmup.
- Twenty-three recurrence checks pass against each baseline and candidate. Daily backfill, weekly/monthly occurrence matching, future/inactive exclusion and due offsets are correct. Repeated page loads retain exactly one instance for each due recurrence/date.
- Tasks GET requests intentionally materialize due recurring instances. These pages are not described as read-only.
- Seven supplemental no-JavaScript checks pass for native filters, explicit-assignee preservation with and without a dashboard bucket, server-open full editor, literal quick-add availability and the explicit column-submit control.
- Five supplemental no-JavaScript write checks pass: literal quick-add retains existing defaults and escapes HTML, full one-off creation/editing persist their fields, and recurrence inputs remain available without enhancement.
- Five source-contract checks confirm unchanged access, queries, POST handlers, recurrence/subtask helpers and move request semantics. Successful moves now reload the current URL to refresh server-rendered date presentation and filtered membership.

## Baseline filter defect corrected

Native Filter submission on the baseline drops a standalone explicit-assignee parameter. This was reproduced. The candidate retains that parameter independently of the dashboard bucket; native no-JavaScript submissions preserve the intended scope with and without the bucket.

## Browser and native workflows

- Baseline and candidate matrices each contain 40 cells: 24 permitted responses and 16 expected access denials. Twenty-four embedded checks pass.
- Eighteen native gstack workflow groups pass: personal/team navigation and filters, literal quick entry, full task creation/editing, checklist creation/completion, explicit column saving, recurrence creation, and archive cancellation/confirmation.
- Two trusted-pointer drag checks pass through the real move endpoint: overdue open task to Done, then back to open. Saved column/status, neutral/completed then overdue date presentation, filtered URL, counts and unique membership are correct after each success reload. The fixture's original column is restored.
- An exact database identity check confirms the recurrence created through the native form has one instance for its template/date and the correct due offset after home and board reloads.
- Candidate checks show no document overflow, PHP diagnostics or unexpected console errors. No application defect or active mutation remains.

## Scope and limits

Coverage is limited to the Tasks home, board/list/full editor, meaningful existing write/recurrence boundaries and shared navigation/embedded behavior. The normal browser uses gstack; isolated supplementary Playwright contexts cover no-JavaScript and trusted-pointer capabilities unavailable in that shared session. All writes use synthetic local records. Attachments, unrelated legacy Tasks pages and outbound communication are outside this scoped verification.

Embedded behavior uses Chromium simulation rather than physical devices. Local runtime is PHP 8.3/MariaDB; exact-head remote PHP 8.1 CI remains a separate gate. Final cumulative validation is recorded separately before release.
