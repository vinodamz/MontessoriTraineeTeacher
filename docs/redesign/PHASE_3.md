# Calm Classroom — Phase 3: persona homes

Baseline: Phase 2 (`4234cfa`, PR #219). Teachers and support staff now land on
Today before any single-module shortcut; the full catalog remains at
`/index.php?all=1`. The shared navigation points back to the same persona home.

Teachers get a compact check-in status, attendance summary, current classroom
work, quick actions, their own duties and leave. The existing attendance form
remains available below the summary, with unchanged field names, CSRF and save
handler. Classroom birthdays use only the user's assigned class.

Teachers with no assigned children can choose a grade to cover only when their
existing Students permission allows marking other classes. Assessment-only
accounts retain their assigned-child scope. The chooser opens the existing
attendance route; it does not grant temporary permissions or invent a handover.

Support staff get their own check-in, duties and leave without loading classroom
records. The transport card uses an existing trip ID, or the transport board's
existing protected open-trip action when a route has no trip yet. Transport
permissions are shared module permissions; there is no per-driver assignment
model to infer. Duty completion uses the existing endpoint and ownership check.

The admin home uses live attendance, payments, overdue invoices, admissions,
staff attendance, pending review queues, notifications, transport and tasks.
Attendance groups retain grade, section and teacher. An unavailable summary is
shown as unavailable, rather than as a fabricated zero. Review links lead to the
existing approval pages; the mockup's unsupported swipe-to-approve, help request
and handover affordances are not presented as working features.

## Validation

All PHP files lint. The configured CI checks pass: deployment safety (14),
CORS/workspace/class attendance/bot regressions, search on SQLite and native
MariaDB, and assessment round-trip/carry-forward (52). The additional workspace
suite passes 108 HTTP assertions plus JavaScript bridge checks. See
[complete local output](phase-3-evidence/ci.txt).

The local HTTP permission suite passes all ten checks, including forged
foreign-class attendance, foreign duty ownership and missing CSRF. Rejected
writes leave stored records unchanged. A manually entered checkout without a
check-in still leaves the existing Check in action available. Evidence:
[permission checks](phase-3-evidence/http-negative.json),
[check-in edge case](phase-3-evidence/checkin-edge.json).

Browser verification uses synthetic local records and the actual PIN login,
forms and PHP handlers. It covers admin, assigned teacher, cover teacher,
assessment-only unassigned teacher, Aya and driver at 390px and 1366px. Saved
attendance, staff check-in and own-duty completion survive reload. The cover
chooser and retained All apps catalog lead to permitted existing routes. No
tested page has PHP warnings, console errors or document overflow.
The driver action opens a real trip, and admin's direct personal Today route
also works. All 16 browser workflow groups pass, including 44px controls and
working observation/notification links. Evidence:
[summary](phase-3-evidence/summary.json), [home matrix](phase-3-evidence/after.json),
[browser workflows](phase-3-evidence/flows.json).

Embedded checks use real API-login/workspace sessions and the actual bridge
script with a simulated native channel in Chromium. They verify authenticated
identity, hidden web chrome, correct offsets and readable dark-card headings.
All 12 persona/viewport combinations pass. Physical Flutter devices were not
tested. See [embedded results](phase-3-evidence/embedded.json).

## Before and after

| View | Before | After |
| --- | --- | --- |
| Admin desktop | [before](phase-3-screenshots/before-admin-1366.png) | [after](phase-3-screenshots/after-admin-1366.png) |
| Admin phone | [before](phase-3-screenshots/before-admin-390.png) | [after](phase-3-screenshots/after-admin-390.png) |
| Teacher desktop | [before](phase-3-screenshots/before-teacher-1366.png) | [after](phase-3-screenshots/after-teacher-1366.png) |
| Teacher phone | [before](phase-3-screenshots/before-teacher-390.png) | [after](phase-3-screenshots/after-teacher-390.png) |
| Cover teacher phone | [before](phase-3-screenshots/before-cover-390.png) | [after](phase-3-screenshots/after-cover-390.png) |
| Assessment-only unassigned phone | [before](phase-3-screenshots/before-unassigned-390.png) | [after](phase-3-screenshots/after-unassigned-390.png) |
| Aya phone | [before](phase-3-screenshots/before-aya-390.png) | [after](phase-3-screenshots/after-aya-390.png) |
| Driver phone | [before](phase-3-screenshots/before-driver-390.png) | [after](phase-3-screenshots/after-driver-390.png) |
