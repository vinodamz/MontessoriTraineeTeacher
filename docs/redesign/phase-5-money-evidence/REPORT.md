# Phase 5 Money validation summary

Candidate: `codex/calm-classroom-phase-5-money`. Baseline: Staff `1b489501`.

This publication-safe report includes commands, counts, outcomes and limitations only. Detailed financial records, fixtures, raw output and screenshots remain private.

## Completed validation

- The full configured regression suite passes, plus native MariaDB and workspace E2E checks. Commands and safe assertion counts appear in `ci-summary.log`.
- Seventy-four HTTP permission, filter and negative-action checks pass. Money, Fees hub, per-child fee management/report, expense ownership and administrator-only routes retain their distinct existing gates. Rejected CSRF, cross-child and privileged writes preserve financial records.
- Eight paired Money GET checks preserve eight protected financial, staff and settings tables. Isolated complete-page renders also succeed inside read-only database transactions.
- Forty-six financial-data checks pass. Independent per-invoice Decimal calculations match dues. Six calendar-month series use exact boundaries and recorded amounts, including fractional values. Cancelled/waived invoices, credits, all expense statuses and future-dated records follow the documented existing definitions.
- New historical detail is administrator-only, with no new payroll detail. Session-local temporary table shadows prove failed queries display unavailable values rather than fabricated zero amounts; shared database tables are untouched.
- Eight supplemental no-JavaScript checks pass for manual calculator URL copying, native tool links, expense disclosures/GET filters and accessible monthly values. One isolated trusted calculator-popup workflow also passes, including native selection/submission and agreement with configured recurring and annual rates. Supplemental Playwright contexts cover capabilities unavailable in the shared gstack session; normal UI checks use gstack.
- Six independent source-contract checks pass: existing access/query/handler contracts remain intact except the equivalent dues sort correction described below.

## Baseline defect corrected

MariaDB rejects the original dues query's aggregate-alias sort expression with error 1247. The original page swallowed that error and displayed an empty dues result. This was independently reproduced. Replacing only the sort expression with its equivalent aggregate expression restores the intended balances; grouping, filters and the balance threshold are unchanged. Candidate dues match the independent invoice/payment calculation.

## Browser and native workflows

- Baseline and candidate browser matrices each contain 54 cells: 26 permitted responses and 28 expected access denials.
- Sixteen embedded checks pass, including identity, navigation offsets and contrast.
- Twenty-one gstack workflow groups and one supplemental calculator workflow pass. Native payment entry persists, settles its invoice and removes its balance from Money. Expense submission, approval and reimbursement persist with the owner-visible review note and correct locked fields. Native filters, tools and clipboard-rejection fallback pass.
- All three baseline Expenses phone overflows are resolved. Candidate checks show no document overflow, PHP diagnostics or unexpected console errors.

## Scope and limits

Coverage is limited to Money, the Fees hub, Expenses list, and meaningful existing workflow/permission boundaries. Legacy Money expense aggregates remain school-wide for permitted users, while nonadministrator expense lists stay own-only. Top-level payment/expense totals retain their lower-bound-only date range, explicitly including future records; the new monthly comparison uses six bounded calendar months. Recorded expenses include all statuses and are not described as cash paid.

Embedded behavior uses Chromium simulation rather than physical devices. Local validation uses PHP 8.3/MariaDB; exact-head remote PHP 8.1 CI remains a separate completion gate. Receipt/OCR uploads and external sharing destinations are outside this scoped redesign verification; no outbound messages were sent.
