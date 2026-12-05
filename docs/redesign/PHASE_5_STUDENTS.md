# Calm Classroom — Phase 5: Students

Baseline: Phase 4 (`29a6a59`, PR #221). This phase refreshes the filtered student
roster and child profile, retains the shared child-record tabs, and self-hosts
the existing Chart.js 4.4.3 dependency for the Students dashboard. The linked
attendance-history tables also receive keyboard-accessible scroll containers
after QA reproduced their pre-existing phone overflow.

## Behavior and adaptations

The roster keeps native name/admission-number search, every existing filter,
all grade choices and import/export/edit tools. Grade counts retain the current
search, academic year, status, active and teacher filters while excluding only
the selected grade. Desktop rows become readable cards on phones. New summaries
use existing school records; inaccessible columns are omitted and failed reads
are distinguished from empty records.

The profile groups identity and real status chips above learning, observation,
attendance, fee and pickup summaries. Existing profile, emergency, guardian,
document, intake approval and parent-form controls remain available. The real
report-management destination is offered only under its existing access rule;
viewing the profile does not generate a share link or send a message.

Learning rings show this month's nonblank ratings out of currently configured
active skills. They do not claim achievement or readiness percentages. Retired,
foreign-grade, unknown and duplicate skill keys do not inflate coverage; raw
stored averages are not normalized against an invented historical scale.
Attendance labels distinguish recorded days from scheduled days and explicitly
include late marks in the attended count. Fee summaries retain existing invoice
and payment semantics, distinguish no invoices from no balance due, and keep
invoice-level overdue amounts distinct from aggregate credits.

All summary inputs are rechecked against existing child visibility. Per-child
fees preserve the admin/Students contract; monthly learning preserves the
Montessori-plus-child-visibility contract. Dated observations and report access
retain the stricter admin/owning-Montessori-teacher rule. No permissions, write
handlers, schema or routes are changed.

Chart.js is the same pinned version already used by the dashboard, copied
unchanged with its MIT license and source map under
`assets/vendor/chart.js-4.4.3/`. Source URLs and hash are in that directory's
README. There is no new dependency or build step; Admissions will reuse this
asset in its separate phase.

## Validation

The new `php tests/student_overview_test.php` regression is included in CI. Its
43 assertions pass on SQLite and MariaDB native prepares using disposable
temporary tables, covering role boundaries, forged child assignments, active
skill accounting, fee/attendance semantics and unavailable queries. The actual
page calls retain their default database connection; optional PDO injection is
only a test seam.

A browser test blocks the former chart CDN: the baseline has no initialized
charts, while this phase loads the local asset with HTTP 200, reports version
4.4.3 and paints all four real chart instances. Native roster filters and profile
disclosures also work with JavaScript disabled.

All planned local checks pass. Browser coverage includes 66 candidate cells
(48 allowed and 18 expected access denials), 34 baseline cells, 16 embedded
views and 25 workflow groups. The 45 HTTP checks, 26 default-path helper checks,
four transactional edge checks, full configured regression suite and extra
workspace E2E checks pass. Native create/open/revoke/approve intake flows persist
correctly; no parent token URLs are retained in evidence. No unexpected PHP,
HTTP or console errors remain.

The attendance-history baseline overflow (571px at a 390px viewport) is fixed:
permitted roles now retain a 390px document, and the labeled region responds to
native ArrowRight scrolling. Synthetic year-format normalization affected only
local fixtures; before/after captures were refreshed consistently.

See the [full QA report](phase-5-students-evidence/REPORT.md) and
[summary](phase-5-students-evidence/summary.json).

| Screen | Before | After |
| --- | --- | --- |
| Desktop roster | [Before](phase-5-students-screenshots/before-admin-roster-1366.png) | [After](phase-5-students-screenshots/after-admin-roster-1366.png) |
| Phone roster | [Before](phase-5-students-screenshots/before-admin-roster-390.png) | [After](phase-5-students-screenshots/after-admin-roster-390.png) |
| Desktop profile | [Before](phase-5-students-screenshots/before-admin-profile-1366.png) | [After](phase-5-students-screenshots/after-admin-profile-1366.png) |
| Phone profile | [Before](phase-5-students-screenshots/before-admin-profile-390.png) | [After](phase-5-students-screenshots/after-admin-profile-390.png) |
| Attendance history | [Before](phase-5-students-screenshots/before-attendance-overflow-390.png) | [After](phase-5-students-screenshots/after-attendance-contained-390.png) |
| Chart CDN blocked | [Before](phase-5-students-screenshots/before-dashboard-cdn-blocked-1366.png) | [After](phase-5-students-screenshots/after-dashboard-cdn-blocked-1366.png) |

Embedded checks use the actual workspace session and bridge with a simulated
native channel in Chromium; physical Flutter devices are not claimed as tested.
