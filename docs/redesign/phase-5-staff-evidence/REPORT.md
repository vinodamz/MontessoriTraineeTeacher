# Phase 5 Staff validation summary

Candidate: `codex/calm-classroom-phase-5-staff`. Local baseline: `881e9b9`; application source is equivalent to the published Admissions parent, with documentation-only evidence differences.

This publication-safe report contains commands, counts, outcomes and limitations only. Detailed fixtures, result payloads, raw logs and screenshots remain private.

## Completed validation

- The full configured regression suite passes. Additional MariaDB and workspace E2E checks pass. See `ci-summary.log` for commands and safe assertion counts.
- Three staff-overview read-only checks pass. Baseline and candidate administrator GET requests leave eight protected tables unchanged, including when an eligible monthly credit is deliberately absent. Temporary local test state is restored.
- Thirty-four HTTP permission, filter and negative-action checks pass. Module/admin gates, self-service scoping and redirects match existing behavior. Forbidden or ignored privileged actions and invalid-CSRF submissions leave protected staff tables unchanged.
- Source-contract checks confirm that existing access gates, leave handlers/preview/query logic, and payroll calculations are preserved.
- Paired browser matrices each contain 24 cells: 14 permitted responses and 10 expected access denials. One permitted route retains its existing self-profile redirect.
- Final normal and embedded overview contrast checks pass after the scoped heading-color correction.

## Final workflow verification

- Nineteen native workflow checks pass: review filters and keyboard controls, approve/reject persistence, payroll periods and pay-state actions, draft issuance, preservation of an existing issued snapshot, applicant scoping, and personal half-day submission/cancellation.
- Fourteen embedded checks pass, including identity, navigation offsets and heading contrast.
- Two final overview contrast refreshes and three targeted saved-note layout refreshes pass. Approved and rejected notes remain readable on phones, and desktop table layout is preserved.
- No new document overflow, PHP diagnostics or unexpected console errors were observed. Expected permission-denial responses are classified separately.

## Existing limitation

The redirected legacy self-profile has a 7px document overflow at a 1366px viewport in both baseline and candidate. It is outside the three redesigned pages and remains unchanged. The redesigned pages show no new document overflow.

## Scope and runtime

Coverage is limited to the staff overview, administrator leave review with preserved personal self-service, payroll, and their meaningful permission/workflow boundaries. Embedded behavior is simulated in Chromium rather than a physical mobile device. Local runtime is PHP 8.3/MariaDB; exact-head remote PHP 8.1 CI remains a separate completion gate.
