# Calm Classroom — Phase 1

Scope: shared tokens, typography and components, based on the supplied
`mtt-redesign-codex` handoff (`design/tokens.css` and `screens/01-Main.png`).
Baseline: `bb02919` (main at the start of this change).

## Implementation

- `assets/css/style.css`: supplied warm-neutral palette, Plus Jakarta Sans type
  scale, flat cards, quiet table headers, status colors, and 44px controls.
  Compatibility aliases let existing Tasks components use the same tokens.
- `includes/header.php`: Google Fonts stylesheet for weights 400–800 and matching
  browser theme color.
- `assets/css/app-workspace.css`: inherit the shared palette and type in embedded
  pages; retain hidden browser chrome, table scrolling and bridge behavior.

This phase does not change page markup, business logic, forms, routes, database
schema or role/module gates. Navigation, persona homes and individual module
layouts remain separate phases from the handoff. Original school branding is
retained; the foundation mockup needs no new decorative imagery.

## Related repositories checked

- [LGManagement](https://github.com/vinodamz/LGManagement): independent
  React/Supabase application. Its parent/teacher identities are not MTT roles.
- [LGTaskManager](https://github.com/vinodamz/LGTaskManager): independent PHP
  application; MTT contains its own merged Tasks module and shared CSS aliases.
- [littlegraduates](https://github.com/vinodamz/littlegraduates): its inquiry proxy
  calls MTT `/crm/book_visit.php` and `/crm/bot_event.php`. No endpoint changes.
- [LittleGraduatesApp](https://github.com/vinodamz/LittleGraduatesApp): embedded
  pages POST token/path to `/app/open.php` and use the existing LGWorkspace ready,
  userId and canGoBack bridge. Native Transport/Staff/Materials screens are not
  restyled by MTT CSS. No Flutter or API changes are required in this phase.

## Verification

Results below use a disposable local PHP/MariaDB environment and synthetic
accounts/children. No school data is used.

Automated results (PHP 8.3, MariaDB, disposable local Docker environment):

- Syntax: all 287 PHP files pass `php -l`.
- `.github/scripts/test_deployment.py`: 14/14 pass.
- CI PHP tests `api_cors_test`, `app_workspace_test`, `class_attendance_test`,
  `bot_flag_test`: pass.
- `assessment_rating_test.php` with a separate test database: 52/52 pass.
- Additional `workspace_e2e_test.php`: 44 bridge, 8 public handoff, 56 external
  handoff HTTP assertions pass; JavaScript routing, history and overflow checks
  pass. These use isolated fixtures, not live external services.
- Chromium computed-style checks: shared font/palette, 44px controls, visible
  prose links and control-link exemptions pass.
- Token contrast: body 16.04:1, muted 6.67:1, primary 5.87:1, success 6.93:1,
  warning 6.37:1, danger 5.76:1, information 7.11:1.

See [regression output](phase-1-regressions.txt). Full native-device Flutter
printing/download behavior is outside this CSS phase's browser checks.

Broader HTTP comparison: 115 safe header-bearing routes requested as admin on
both the baseline and redesign. Each returned 108 HTTP 200 responses and the
same seven missing-record responses, with no PHP diagnostic output or
HTTP 500 responses. Nine token-context, one-off import, backup and external
handoff routes were deliberately excluded. This sweep is distinct from the
browser viewport checks; see [route inventory](phase-1-http-sweep.json) and
[summary](phase-1-http-sweep.txt) for exact coverage and fixture gaps.

Real browser matrix: 29 admin, 12 teacher and 8 support-staff routes at 390px
and 1366px, before and after (196 visits; 98 matched status pairs). No PHP
warnings or HTTP 500s. The four CRM API-style URLs still require their API
credentials (401); support staff's existing `/today.php` restriction (403)
is unchanged. Requests without required record IDs were recorded separately;
valid observation and trip fixtures were subsequently added for supplemental
checks. These known cases are not successful page-render tests.

Local browser workflows passed:

- Admin PIN login and creation of teacher/support accounts through the user UI.
- Teacher attendance late mark and note survive save/reload.
- Teacher saves a dated observation through the form.
- Support staff requests leave; admin approves it; support sees the approval.

See [workflow results](phase-1-flows.json). Phone QA also found and fixed staff
page table overflow and undersized admin controls; table scrolling is scoped
to screen media so printed tables retain their normal layout.

### Representative screenshots

| Persona / viewport | Before | After |
| --- | --- | --- |
| Admin / 390 | [before](screenshots/before-admin-390.png) | [after](screenshots/after-admin-390.png) |
| Admin / 1366 | [before](screenshots/before-admin-1366.png) | [after](screenshots/after-admin-1366.png) |
| Teacher / 390 | [before](screenshots/before-teacher-390.png) | [after](screenshots/after-teacher-390.png) |
| Teacher / 1366 | [before](screenshots/before-teacher-1366.png) | [after](screenshots/after-teacher-1366.png) |
| Support / 390 | [before](screenshots/before-support-390.png) | [after](screenshots/after-support-390.png) |
| Support / 1366 | [before](screenshots/before-support-1366.png) | [after](screenshots/after-support-1366.png) |

Workflow screenshots: [saved attendance](screenshots/flow-attendance-390.png),
[approved leave](screenshots/flow-leave-approved-390.png).

Supplemental checks: 8 populated/fixed routes at both viewport widths, on both
versions. All 16 redesign visits returned 200, without PHP diagnostics, console
errors or document overflow. The four corrected admin/staff phone routes now
have a 390px document width.

Embedded checks: three roles at both widths, before and after (12 cases), using
real API login and POST `/app/open.php` sessions plus a browser shim for Flutter's
`LGWorkspace` JavaScript channel. The actual bridge script emits ready, applies
`html.lg-workspace`, and hides the global header. The new embedded palette/font
match the ordinary web theme, with no console errors or overflow. A plain MTT
tab with the same session correctly keeps its header; embedded mode requires
the app channel or a parent frame. This is browser emulation, not a physical
Android/iOS device run.

Detailed browser evidence: [summary](phase-1-browser-summary.json) (106 comparisons
including eight populated-fixture cases), [initial matrix](phase-1-browser-matrix.json),
[supplemental checks](phase-1-supplemental.json), and
[embedded checks including bridge user identity](phase-1-embedded.json).

| Embedded / 390px | Before | After |
| --- | --- | --- |
| Admin | [before](screenshots/before-embedded-admin-390.png) | [after](screenshots/after-embedded-admin-390.png) |
| Teacher | [before](screenshots/before-embedded-teacher-390.png) | [after](screenshots/after-embedded-teacher-390.png) |
| Support | [before](screenshots/before-embedded-support-390.png) | [after](screenshots/after-embedded-support-390.png) |

Keyboard smoke check passed: Escape closes the PIN dialog; numeric keys plus
Enter complete sign-in. Full-page workflow captures include the saved Late
mark/note and the Approved leave state (the narrow request table is scrolled
to its status column in the screenshot).
