# Calm Classroom — Phase 5: Tasks

Baseline: Money (PR #225). This final module phase refreshes the Tasks landing,
board and list while keeping existing task URLs, access and write contracts.

## Behavior and adaptations

The personal landing continues to show up to ten open tasks from its existing
assigned-user query. Whole-team column counts remain a separately labeled
summary. Board cards use configured column names and actual task priorities,
dates, assignments and subtask progress. Completion is not relabeled as a
weekly total when the existing query has no such time window.

Quick add creates a literal task title through the existing CSRF-protected
create action. It does not infer people or dates from natural language; the
full editor retains assignment, due date, recurrence and other supported
controls. Native forms and routes remain the fallback for keyboard and
JavaScript-disabled use.

Native filters now retain the existing standalone `assigned_to_user_id` query
alias even without a dashboard bucket. Its SQL predicate is unchanged. Quick
add retains the current query/filter state, and list column changes have an
explicit Save column button. Full recurrence fields remain available without
JavaScript, while the existing script progressively hides inactive controls.
Successful board moves reload the current filtered URL after saving so column
changes also refresh server-rendered due-date warnings and visible membership.
Completed tasks show their actual due/scheduled date, without an overdue claim.

Existing recurrence materialization on page visits is preserved. Tasks GET
requests therefore are not described as universally read-only. No schema,
framework or dependency change is introduced.

## Validation

Local validation passes: 40 baseline and 40 candidate role/viewport cells
(each 24 allowed and 16 expected denials), 24 embedded cases, 18 native workflow
groups and two trusted drag transitions, 45 HTTP checks, 23 recurrence checks
on each version, and 7 no-JavaScript read plus 5 native write checks. All
configured regression commands and additional workspace/native MariaDB checks
pass. Native creation, editing, checklist completion, recurrence and archive
confirmation persist correctly. Overdue open-to-Done and Done-to-open moves
refresh the saved column, warning presentation and current filtered URL.

The original standalone-assignee filter loss was reproduced; native candidate
submissions preserve that alias with and without a dashboard bucket. Repeated
page visits create no duplicate recurrence instances. No candidate overflow,
PHP diagnostics or unexpected console errors were observed.

See [the validation report](phase-5-tasks-evidence/REPORT.md),
[count summary](phase-5-tasks-evidence/summary.json) and
[sanitized command results](phase-5-tasks-evidence/ci-summary.log).
New screenshots, detailed synthetic records and raw logs stay private under
`/workspace/scratch/mtt-phase5-tasks-e2e`; no new screenshots are published.
Embedded checks simulate a native channel in Chromium, not physical Flutter
devices. Attachments and unrelated legacy Tasks routes are outside the focused
phase checks. Exact-head GitHub PHP 8.1 CI is verified separately before release.
