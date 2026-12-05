# Calm Classroom — Phase 2: navigation and search

Baseline: Phase 1 (`b6c9564`, PR #218). This phase introduces the shared desktop
sidebar, phone navigation and keyboard search from Sidebar, TeacherDesk, TabBar
and Search handoff screens. It preserves the existing role/module/duty gates.

The staff app supplies its own native chrome: embedded pages hide the new
navigation and retain their existing authenticated workspace bridge.

Search is read-only and returns only existing permitted profile links. Student
and parent results follow the Students profile permission model (admin or
Students module sees all; assessment-only users see their own assignments).
Staff results follow Staff profile permissions, rather than treating the Staff
module as permission to view everybody's record.

## Automated validation

All PHP files lint. Existing CI checks pass, including 14 deployment checks,
52 database assessment assertions, and the CORS/workspace/attendance/bot tests.
The new search suite passes 55 assertions on SQLite and native MariaDB. It is
included in the CI workflow. Additional workspace bridge tests pass 108 HTTP
assertions plus JavaScript routing/history checks.

The real local HTTP search suite passes 28 checks: authentication, module gates,
foreign-child/family exclusion, staff self-only access, malformed queries, literal
wildcards and minimal result fields. A real API token was logged in, used for a
workspace search, revoked, then rejected with HTTP 401 on the same session.

Evidence: [CI output](phase-2-ci.txt), [search HTTP checks](phase-2-search-http.json),
[token revocation](phase-2-token-revocation.json).

## Browser verification

Admin, teacher and support navigation fits both 390px and 1366px. Tests confirm
module gates, 44px navigation targets, drawer focus trapping, Escape/focus
restoration and the account entry. Search passes Ctrl/Cmd-K, Tab/Shift-Tab,
arrow/Enter selection, no matches, rapid close/reopen and hostile-label text
rendering. Restricted teachers find only their own children/families; staff-only
users find only themselves. Unsupported users have no search control/shortcut.

Sixteen representative module page/viewport checks pass without PHP warnings,
console errors or overflow. Profile pages select one parent navigation section;
exact Attendance/Leave links take precedence. Print hides all global navigation
and removes the sidebar gap. Three 390px JavaScript-disabled checks retain
working native navigation links without overflow.

| View | Before | After |
| --- | --- | --- |
| Admin desktop | [before](phase-2-screenshots/before-admin-1366.png) | [after](phase-2-screenshots/admin-1366.png) |
| Admin phone | [before](phase-2-screenshots/before-admin-390.png) | [after](phase-2-screenshots/admin-390.png) |
| Teacher phone | [before](phase-2-screenshots/before-teacher-390.png) | [after](phase-2-screenshots/teacher-390.png) |
| Support phone | [before](phase-2-screenshots/before-support-390.png) | [after](phase-2-screenshots/support-390.png) |

Additional screenshots: [desktop search](phase-2-screenshots/admin-search-1366.png),
[phone search](phase-2-screenshots/admin-search-390.png),
[drawer](phase-2-screenshots/admin-390-drawer.png),
[restricted search](phase-2-screenshots/qa-restricted-search.png),
[print](phase-2-screenshots/print-profile.png).

Final totals: 18 integrated UI checks, 16 module page/viewport checks, six
embedded-mode checks, a print check and three true JavaScript-disabled role
checks pass. Embedded mode hides sidebar/topbar/tabs, resets the main offset,
blocks global Ctrl-K and preserves correct bridge user identity. A 400-character
unbroken result label wraps inside the phone dialog without horizontal overflow.
Embedded checks emulate Flutter's channel in Chromium; physical-device testing
is not claimed.
