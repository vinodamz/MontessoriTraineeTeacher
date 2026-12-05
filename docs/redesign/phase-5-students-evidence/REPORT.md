# Phase 5 Students local QA

Candidate branch: `codex/calm-classroom-phase-5-students`. Baseline: Phase 4 `29a6a59`, archived at `/workspace/scratch/mtt-phase4` and served on port 3001. Candidate remains on port 3000. All fixtures are synthetic and local; no external messages or production endpoints were used.

Status: all planned local checks passed. No open product defects or running browser work. Exact-head remote CI remains the final release gate.

## Completed checks

- Full configured suite passes: all PHP syntax, 14 deployment safety regressions, CORS/workspace/class attendance/bot/search regressions, assessment unit and dedicated `mtt_test` database checks, materials autosave ordering, and the new student-overview regression (43 assertions on SQLite). Additional checks pass with MariaDB native prepares (43 overview assertions and search permissions) and workspace E2E (108 HTTP assertions plus JavaScript bridge cases). See `ci.log`.
- 45 HTTP cases pass: baseline/candidate roster filter parity, normal and restricted class scopes, rendered profile sections and actual marker exclusion, direct protected-route denials, and denied non-admin intake approval. See `http.json`.
- 26 real-data helper checks pass against the synthetic school database. A separate four-case transactional check confirms cross-invoice credit/overdue semantics, cancelled/waived exclusions, retained permitted observation history when new observations are disabled, and rollback of all temporary edge fixtures. See `helper-smoke.json` and `helper-edge.json`.
- Students-only user 11 can read the existing authorized fee scope, but receives no learning or observation summaries. Montessori-only user 4 sees only assigned children, learning and own dated observations, with no fees. Students+Montessori user 2 retains authorized foreign monthly learning summaries but cannot read foreign dated observation history. Own/foreign marker strings and distinct fee values are present in fixtures and absent from denied responses.
- Active configured learning coverage is 2/32 for child 1 despite duplicate teacher ratings, retired and unknown skill IDs, unrated entries, and prior-month ratings. Child 4 has 1/31. Settled invoices remain distinct from no invoices. See `fixtures.json`.
- A fresh isolated Chromium context blocks public chart CDNs. The Phase 4 baseline has no Chart runtime under that restriction; the candidate loads its local asset with HTTP 200, exposes Chart.version 4.4.3, and creates painted chart canvases with positive dimensions and no runtime errors. See `supplemental-network-nojs.json` and paired dashboard screenshots.
- JavaScript-disabled Chromium performs a real native GET filter submission and returns the expected Daycare child; the profile disclosure opens with keyboard Space and remains usable without horizontal overflow. These supplemental checks do not take over the shared gstack browser.

## Browser evidence

Both before/after matrices contain 34 role-route-width cells at 390/1366px: 24 permitted pages and 10 expected 403s each. Native browser workflows pass for all roster filters, preserving other filters across grade tabs, empty/reset states, invoice and learning summaries, edit/details navigation, permission gates, chart month selection, and actual bar-chart navigation to the Nursery roster. All four local Chart canvases are instantiated. Nine native parent-link/intake groups also pass: generation, opening the local public form, revocation with generic 404, regeneration, approval with automatic revocation, appearance in the enrolled roster, and native draft creation through Add child → Parent fills form. The new draft persists active=1 and intake_pending, remains hidden from the default enrolled roster, appears in the intake filter, and its generated link is revoked with generic 404. No token URLs are retained in evidence. Final evidence totals are 66 unique candidate cells (34 primary plus 32 shared-tab cells): 48 allowed clean views and 18 expected 403s. There are 16 native workflow groups plus 9 token/intake groups, and 16 embedded views. Embedded readiness/identity, hidden navigation, zero inherited offsets, and error/overflow checks all pass. See `tabs.json`, `flows.json`, `token-intake.json`, and `embedded.json`. Candidate successful page captures have no document overflow, PHP diagnostics, or console errors. Expected 403 failed-resource messages are classified separately.

## Fixture corrections and fixes

The inherited synthetic child fixtures used the long academic-year format `2026-2027`, while the application uses `2026-27`. This initially produced an empty default roster in both versions. Only synthetic fixture fields were normalized, and affected comparison captures were refreshed. Empty-fixture images are retained separately for traceability. Paired roster screenshots show five enrolled children before mutation; successful approval of synthetic child 7 subsequently raises the live enrolled roster to six. No product fix was needed for this issue.

The new roster's report action was adjusted during implementation to use the stricter report/history permission; a permitted foreign monthly summary links to the Learning record instead. Final HTTP checks verify that foreign report/history links are absent.

A shared-tab smoke check found an existing phone overflow in `students/attendance_history.php`: the document was 571px wide at a 390px viewport in both baseline and candidate. The two history tables now use labeled keyboard-focusable horizontal scroll regions; no data/query behavior changed. Eight targeted browser rechecks (a subset of the 32 shared-tab cells) pass for roles, widths and expected denial; native ArrowRight scrolls the focused mobile region, the document stays 390px wide, and desktop remains unchanged. Syntax/diff checks pass after this markup fix. See `attendance-focused.json`, `tab-overflow-baseline.json`, and `after-attendance-contained-390.png`.

## Limits

This is targeted student-list/profile/dashboard and shared-tab coverage, not every application route. Embedded WebView testing uses Chromium channel simulation, not a physical Android/iOS device. Local runtime is PHP 8.3/MariaDB; the committed head must pass the configured GitHub PHP 8.1 workflow before phase completion. No deployment is performed by QA.

## Representative evidence

Paired roster/profile screenshots use `before-` and `after-` prefixes with role and width, including `admin-roster-390.png`, `admin-roster-1366.png`, `teacher-profile-390.png`, and `students_only-profile-390.png` (see matrix JSON for exact names). Chart independence has dedicated `before-dashboard-cdn-blocked-1366.png` and `after-dashboard-cdn-blocked-1366.png`. Final focused workflow images include `after-attendance-contained-390.png`, `flow-intake-approved-390.png`, and `flow-new-intake-revoked-390.png`. Embedded captures are under `after/embedded-*.png`.
