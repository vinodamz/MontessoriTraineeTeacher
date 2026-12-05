# Calm Classroom — Phase 5: Staff

Baseline application: Admissions (PR #223).

This phase refreshes the staff roster overview, administrator leave review and
monthly payroll presentation. It retains the Phase 4 self-service leave flow and
all existing module, administrator and ownership boundaries.

## Behavior and adaptations

The overview uses recorded attendance, pending leave requests, effective pay
structures and stored payslips. Missing attendance is labeled as unmarked;
inactive accounts remain distinct from daily attendance. Current gross pay and
issued net pay are labeled separately. Pay-structure coverage does not imply
that payroll has been reviewed or issued.

New overview summaries use read-only queries. They do not call the existing
leave-credit synchronization or payroll-draft reconciliation helpers. Leave
balances and payroll drafts remain available through their existing routes.
No automatic cover assignment or payroll deadline is invented from the mockup.

Administrator leave review presents pending requests before request history,
while retaining the native decision fields, optional notes, balance controls
and existing approval side effects. Nonadministrators retain their own
self-service form, preview and cancellation controls. Payroll retains its
existing month/year inputs, calculations and review/issue destinations.

## Validation

All planned local checks pass: 24 candidate and 24 baseline role/width cells
(14 allowed and 10 expected denials each), 14 embedded cases, 19 native workflow
groups, 34 HTTP permission/filter/negative-action checks, and the full configured
regression suite plus workspace E2E checks.

Three read-only overview checks leave eight protected tables unchanged, even
with an eligible monthly credit deliberately absent. Source comparisons retain
the original overview gates/aggregates, leave preview/handlers/queries and
payroll calculations. Native approval/rejection, personal half-day application
and cancellation, payroll-period selection and draft issuance persist correctly.
An existing issued snapshot remains unchanged.

Final focused checks verify light headings on dark panels in normal and
embedded modes, and readable saved decision notes on phones. The three
redesigned pages fit their viewports. A redirected legacy self-profile retains
its existing 7px desktop overflow; that separate destination is unchanged.

See the [QA report](phase-5-staff-evidence/REPORT.md),
[count summary](phase-5-staff-evidence/summary.json) and
[sanitized command results](phase-5-staff-evidence/ci-summary.log).
Detailed fixtures, full result payloads, raw logs and paired screenshots remain
in the private local QA workspace at `/workspace/scratch/mtt-phase5-staff-e2e/`.
They are not included in this publication.

Embedded checks use a simulated native channel in Chromium, not physical
Flutter devices. Local PHP 8.3/MariaDB checks are followed by exact-head remote
PHP 8.1 CI before phase completion.
