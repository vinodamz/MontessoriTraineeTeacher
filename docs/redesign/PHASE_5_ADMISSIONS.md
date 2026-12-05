# Calm Classroom — Phase 5: Admissions

Baseline: Students (`90e6123`, PR #222). This phase refreshes the existing
pipeline board and separate raw-Leads list, and reuses the self-hosted Chart.js
4.4.3 asset on the Admissions dashboard.

## Behavior and adaptations

The board retains actual configured stage codes, existing owner/search filters,
stage transitions, owner reassignment and lost-reason rules. Raw Leads remain
in their existing separate list. Board, Lead list, Calendar and Reports controls
link to existing routes; secondary administration and contact tools remain
available without crowding the cards. Card details and follow-ups come from
existing records, not mock examples.

Summary labels distinguish filtered pipeline rows from the existing global
revenue projection and owner-only follow-up query. No mock bot-handled rate,
conversion statistic, median or promised next action is invented. The Leads
list retains its native GET fields and default Leads-only scope.

The dashboard loads the same pinned Chart.js version from the shared local
asset, with its existing MIT license and source map. There is no new dependency
or build step.

The board's Lost-reason dialog now removes its keyboard/focus listeners on every
close path, closes idempotently, traps focus and returns to its initiating
control. The previous Cancel/backdrop path left an Escape listener attached.
Stage-picker counts now refresh after DOM relocation. Confirmed moves reload the
same filtered URL so probability defaults and summary values come from the
existing server writer rather than duplicated client-side business rules.

## Automation endpoint audit

[The API authentication audit](CRM_API_AUTH_AUDIT.md) explains why the four
findings routes return HTTP 401 to ordinary web sessions, including admins.
They require the existing separate machine secret. Production navigation and
browser code do not link to those endpoints. The audit records existing method
behavior candidly, and local probes avoid write-capable valid payloads.
Endpoint authentication, handlers and secret settings remain unchanged.

## Validation

The configured regression suite and extra workspace E2E checks pass. The 55
HTTP checks retain board/list filter parity and existing CRM module scope;
invalid stages, missing Lost reasons, unknown records, invalid CSRF and forbidden
writes leave family and audit checksums unchanged. The separate API audit passes
all 18 checks without changing authentication or CRM records.

A fresh browser context with the former chart CDN blocked loads the local
Chart.js asset with HTTP 200, reports version 4.4.3 and paints all four dashboard
charts. The same blocked baseline has no Chart runtime. Native board search and
Lead-list filters also work with JavaScript disabled.

The paired browser matrix covers 32 cells per version: 20 allowed views and 12
expected access denials. The original Lost-dialog stale Escape-listener failure
is reproduced separately; the candidate passes repeated cancellation, keyboard
focus trapping and focus restoration. All 23 interactive workflow groups and
18 embedded views pass, including a trusted mouse drag with persisted stage,
server acknowledgement and matching counts, and an actual funnel-bar click.
No unexpected PHP, console, HTTP or document-overflow issue remains.

Desktop Lead-list status badges and Open actions retain their intrinsic width;
the final phone cards and desktop rows are checked after that targeted fix.

See the [full QA report](phase-5-admissions-evidence/REPORT.md) and
[summary](phase-5-admissions-evidence/summary.json).

Before/after screenshots are retained in the originating chat workspace at
`/workspace/scratch/mtt-phase5-admissions-e2e/`. They are not included in this
publication while permission to export the synthetic QA images is pending.

Browser writes use synthetic local families with no real contact details or
outbound messages. Embedded checks simulate the native channel in Chromium and
do not claim physical Flutter device coverage.
