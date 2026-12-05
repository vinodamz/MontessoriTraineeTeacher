# Final cumulative release validation

Tested application source: `c846ac0fbd12d9e3cf04a8a3ddaa62aa1929dadd`. All checks use the local synthetic environment; no production operation is performed by this validation.

This publication-safe report contains commands, counts, outcomes and limitations only. Detailed fixtures, payloads, raw logs and screenshots remain private.

## Regression and permission checks

- The configured regression suite passes once on the final application source, plus native MariaDB search/student-overview checks and workspace E2E. See `ci-summary.log` for commands and safe assertion counts.
- Thirty-three scoped HTTP/authentication/search checks pass. Distinct module gates remain intact across Money, Fees, Students, Expenses, Staff, Tasks and classroom tools. Restricted child search excludes foreign records; staff-only search remains self-only; administrator results remain bounded.
- The final pass reuses the prior phase fixtures and does not repeat every phase-specific data test. Prior phase reports retain their focused recurrence, financial-data, filter and autosave regression evidence.

## Browser and persisted-save checks

- All 78 browser checks pass: 52 route/viewport cells, 12 embedded cells, eight keyboard/navigation/search groups and six save/restore checks across three workflows.
- The page matrix covers login, role-specific homes, classroom daily tools, Students, Admissions, Staff, Money/Fees/Expenses, and Tasks at both widths. No document overflow, PHP diagnostic, unexpected console error or dark-heading contrast failure was observed.
- Shared keyboard checks cover administrator/teacher Ctrl/Meta+K search, arrow/Enter result navigation, Tab/Escape/focus restoration, phone Me/More drawers, and omission of search controls for unsupported roles.
- Embedded checks confirm identity, hidden web navigation, offsets, keyboard guards, geometry and contrast.
- Attendance, material condition and task-column saves persist after reload. Their original synthetic state is restored, including removal of two new local fixture rows created by existing bulk/walker behavior. Final read-only browser verification confirms restoration.
- No application fix, blocking finding, active command or pending mutation remains from this cumulative pass.

## Source integrity

The run begins at the source commit above, with only an owner-managed evidence-log edit in the worktree. QA makes no repository changes. Hash comparison confirms all 464 tracked non-documentation files remain unchanged, and HEAD still matches the tested source commit.

## Scope and limits

Coverage samples the redesigned routes and meaningful cross-module boundaries at 390px and 1366px; it is not an exhaustive sweep of every legacy endpoint. Embedded behavior is simulated in Chromium, not a physical-device test. All saved data is synthetic and local, and prior fixture state is restored where practical after persistence is verified.

The previously documented 7px desktop overflow on the unchanged linked legacy staff profile remains outside this release matrix. There are no claims about production behavior from these local tests. The release owner handles release decisions and any subsequent read-only production verification.
