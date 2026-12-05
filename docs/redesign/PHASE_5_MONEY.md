# Calm Classroom — Phase 5: Money

Baseline: Staff (PR #224). This phase refreshes the Money overview, Fees tools
and Expenses ledger using their existing routes and access contracts.

## Behavior and adaptations

The Money overview keeps its existing fee-payment, open-invoice and expense
aggregates. Date labels describe their actual month-start-onward scope, including
future-dated records. Recorded expenses include every existing status and are
not presented as cash paid or profit. Outstanding counts describe children,
matching the existing per-child query. Fractional balances remain visible.

QA reproduced an existing MariaDB failure in the dues query: its sort expression
referenced aggregate aliases. The sort now uses the equivalent explicit
aggregate expression. Grouping, invoice filters, balance predicate and sort
direction are unchanged; the restored rows and totals match an independent
invoice/payment calculation. The previous swallowed failure appeared as no
dues, so that baseline result is not treated as the expected financial value.

A new read-only six-calendar-month comparison is available only to admins.
Its bounded date window is distinct from the existing open-ended summary
queries. Real amounts are available in a table as well as the bars; failed
queries show unavailable states instead of fabricated zeros. The mockup's
unsupported net-profit, salary breakdown, bulk reminders and instant payment
actions are not invented.

Module contracts stay separate. Money fee aggregates permit the existing Fees
or Students access; Fee tools still require Fees, while per-child fee and
student-report links require Students or admin. Expense lists retain their
own-record scope for nonadmins. New historical detail does not extend those
nonadmin permissions, and payroll data is not added to the combined dashboard.

Fees tools retain current calculator/configuration values and all existing
guide destinations. The calculator link is exposed in a readonly field, with
copy feedback and a manual fallback when clipboard access is unavailable.
Expense filters, statuses, receipt links, aggregate scope and the newest-200
record limit remain unchanged. Native filters work without new JavaScript.

## Validation

Local validation passes: 54 baseline and 54 candidate role/viewport cells
(each 26 allowed and 28 expected denials), 16 embedded cases, 22 native workflow
groups, 74 HTTP checks, 8 read-only invariants across 8 tables, 46 financial-data
checks and 8 no-JavaScript checks. All configured regression commands and the
additional workspace E2E/native MariaDB checks pass. Actual payment/settlement
and expense submission, approval and reimbursement persist correctly. All
three baseline Expenses phone overflows are resolved.

See [the validation report](phase-5-money-evidence/REPORT.md),
[count summary](phase-5-money-evidence/summary.json) and
[sanitized command results](phase-5-money-evidence/ci-summary.log).
Full screenshots, detailed fixture payloads and raw logs remain private under
`/workspace/scratch/mtt-phase5-money-e2e`; no new screenshots are published.
Embedded checks simulate the native channel in Chromium, not physical devices.
Receipt/OCR uploads and external sharing are outside this scoped verification.
Exact-head GitHub PHP 8.1 CI is verified separately before the next phase.
