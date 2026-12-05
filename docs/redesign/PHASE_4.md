# Calm Classroom — Phase 4: daily tools

Baseline: Phase 3 (`f97aede`, PR #220). This phase updates sign-in, classroom
attendance, observations, daily materials checks, leave and transport trips.
Existing write handlers, CSRF fields, permission checks and database schema are
preserved.

## Behavior and mockup adaptations

- Sign-in starts with name search and up to four profiles used successfully on
  this device. Only profile IDs are stored locally; PINs are never stored there.
  The PIN sheet retains the existing 4–6 digit login and lockout rules, with
  focus trapping/restoration, native keyboard activation and recoverable network
  feedback. Login already required JavaScript; a disabled-script message now
  makes that requirement explicit.
- The original generated Montessori illustration is used as decorative desktop
  login artwork at `assets/img/montessori-login.png`. It has an empty alternative
  text, intrinsic dimensions, asynchronous decoding and lazy loading; the phone keeps the
  supplied logo and compact layout. No student photos or fabricated identity
  images were introduced.
- Attendance defaults teachers to their assigned class. Explicit grade/All
  views retain existing covering permissions; restricted teachers remain
  restricted. Large tiles cycle all five existing statuses. Native selects and
  notes remain usable without JavaScript. The existing behavior of saving
  untouched children as Present is stated beside the save action.
- Observation entry offers a child chooser within the existing ownership and
  opt-in rules, then real configured areas/skills, ratings, evidence and next
  steps. It retains the existing single-child writer and idempotency token;
  unsupported mock multi-child/photo/parent-sharing controls are omitted.
- Materials checks offer a one-item view with four quick conditions and the
  complete existing ten-condition selector. Full-sheet mode, media, filters and
  history remain available. Progress reflects acknowledged saves. “Rest are
  good” states its existing shelf scope, including items hidden by search.
- Leave shows the actual balance, native accessible dates with readable date
  text, and an estimate using existing duration/allocation helpers. The estimate
  uses current balance and explicitly defers final paid days to approval and
  payroll. It does not submit or approve requests; balance reads retain the
  existing lazy credit maintenance. Non-admin previews force the caller's ID.
- Transport prioritizes real trip progress and the next pending stop, while
  preserving all stop actions, undo, trip controls and manual alert links. No
  geographic map, SOS contact, distance or location-sharing claim is fabricated
  where the existing page has no verified capability.

## Validation

The materials autosave race was reproduced against Phase 3: rapid changes
started concurrent writes and could confirm a newer select value before its
request was acknowledged. The scoped fix serializes each material's requests,
records the acknowledged snapshot and retains a newer local draft. The new
`node tests/materials_autosave_test.cjs` regression fails on the baseline and
passes on the candidate; it is included in CI.

The leave-preview HTTP suite passes 17 checks, including distinct caller/target
balances, forged user IDs, unauthenticated access, invalid dates/types/half-day
values, array parameters, and unchanged request counts. Synthetic fixtures are
restored after these checks.

All configured local checks pass: PHP syntax, deployment safety, workspace/CORS,
attendance, bot flag, search, assessment (17 unit and 52 database assertions),
materials autosave, and the extra workspace E2E suite (108 HTTP assertions plus
bridge JavaScript). Local PHP is 8.3; the committed head also requires GitHub's
configured PHP 8.1 check before this phase is complete.

Browser QA passes 32 candidate route/persona/width views against 32 baseline
captures, eight expected-denied views, 14 embedded views and 24 real workflow
groups (11 login, nine daily-tool and four supplemental). The 44 HTTP checks
cover permission boundaries and leave previews. Six JavaScript-disabled views,
two native form roundtrips and the corrected manual-save guidance pass. No
unexpected HTTP/PHP/console errors, horizontal overflow or record leaks were
observed. Four old no-ID observation chooser views returned the expected baseline
404; permitted empty choosers now return 200.

See the [full report](phase-4-evidence/REPORT.md) and
[machine-readable summary](phase-4-evidence/summary.json). Embedded checks use
Chromium with the actual workspace session/bridge and a simulated native channel.
Physical Flutter devices are not claimed as tested. All data and uploaded photo
swatches are local synthetic fixtures; no live requests or messages were sent.

| Screen | Before | After |
| --- | --- | --- |
| Desktop sign-in | [Before](phase-4-screenshots/before-anonymous-login-1366.png) | [After](phase-4-screenshots/after-anonymous-login-1366.png) |
| Phone PIN | [Before](phase-4-screenshots/before-anonymous-pin-390.png) | [After](phase-4-screenshots/after-anonymous-pin-390.png) |
| Attendance | [Before](phase-4-screenshots/before-teacher-attendance-390.png) | [After](phase-4-screenshots/after-teacher-attendance-390.png) |
| Observation | [Before](phase-4-screenshots/before-teacher-observe-390.png) | [After](phase-4-screenshots/after-teacher-observe-390.png) |
| Materials | [Before](phase-4-screenshots/before-teacher-materials-390.png) | [After](phase-4-screenshots/after-teacher-materials-390.png) |
| Leave | [Before](phase-4-screenshots/before-driver-leave-390.png) | [After](phase-4-screenshots/after-driver-leave-390.png) |
| Driver trip | [Before](phase-4-screenshots/before-driver-trip-390.png) | [After](phase-4-screenshots/after-driver-trip-390.png) |

The screenshots directory also includes desktop counterparts, restricted roles,
embedded mode, native fallbacks, and saved workflow results.
