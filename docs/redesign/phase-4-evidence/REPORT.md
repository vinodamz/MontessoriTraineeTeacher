# Phase 4 local QA report

Current candidate: `codex/calm-classroom-phase-4`; comparison: Phase 3 `f97aedea45040bcaf32cd08138e545e7cd884000`.

The local test environment uses PHP 8.3, MariaDB, and synthetic accounts/children/materials. The separate `mtt_test` database is reserved for assessment regression tests. No live endpoints, real contacts, or outbound messages were used. The candidate is served on port 3000 and the retained Phase 3 archive on port 3001.

Status: all planned local checks passed; no open product defects. Exact-head remote CI remains the coordinator’s final gate.

## Checks completed

- Configured checks pass: all PHP syntax, 14 deployment safety regressions, CORS, workspace security, class attendance, bot flag, search permission tests, assessment ratings (17 unit and 52 database assertions), and the new materials autosave ordering regression. Extra checks include search with MariaDB native prepares and workspace E2E (108 HTTP assertions plus bridge JavaScript checks). See `ci.log`.
- The committed materials regression reproduces the Phase 3 failure and passes the candidate. See `autosave-baseline.log` and `ci.log`.
- 32 candidate role-route-width views at 390 and 1366px return 200, without horizontal document overflow, PHP diagnostics, or console errors. The corresponding 32 Phase 3 captures are retained. Four old no-ID observation chooser views return the expected baseline 404; the candidate now renders an empty permitted-child chooser. See `after.json`, `before.json`, and paired screenshots.
- 17 leave-preview HTTP cases pass, including forged target IDs retaining the caller's 1.25-day balance while the other synthetic user's balance is 9.75, administrator target selection, unauthenticated redirect, invalid dates/type/half-day/array inputs, and no leave request creation. Existing lazy credit maintenance from the balance helper remains possible. See `leave-http.json`.
- 27 daily-tool scope and permission HTTP cases pass: teacher own-class defaults, explicit permitted covering, restricted forged scope, unassigned users, observation enabled/ownership gates, protected modules, unknown child, and atomic rejection of a mixed-class attendance batch without database changes. See `permissions-http.json`.
- Six real JavaScript-disabled Chromium views pass: native form controls remain usable for attendance, observation, materials, leave, and trip, and login explains its existing JavaScript requirement. Native attendance POST and native materials full-sheet POST preserve field values; materials roundtrips 294 condition/note fields. A native shelf Rest are Good POST also succeeds and preserves the existing marked exception. A new no-JS guidance issue was found and fixed: the static message now explicitly tells users to press Save, while enhanced JavaScript still shows autosave status. The targeted rendered-text recheck passes (`nojs-materials-copy.json`). See `nojs.json`, `nojs-*-submit.json`, and screenshots.

- Eight expected-denied browser views pass: teacher transport and driver attendance/observation/materials at both widths return 403 without PHP diagnostics or leaked records. Their expected failed-resource console entries are classified separately in `denied-browser.json`.

## Browser workflow evidence

- 11 login groups pass: blank shared-device roster, substring and no-match search, native keyboard controls and modifier handling, focus trap/restore, wrong PIN, network retry, four-digit login, local recent-profile clearing, and real six-digit login. See `login-flows.json`.
- Nine primary workflow groups pass: attendance five-state cycling and saved note reload; bulk-present preserving exceptions; observations selected across areas and saved while filtered from view; delayed materials autosave that blocks Next until the final condition/note is acknowledged; half-day leave estimation and request, administrator approval and requester reload; driver trip start, pickup, absent stop and completion. See `flows.json`.
- Four supplemental groups pass: saved observation ratings/evidence/next steps; actual synthetic photo upload and loaded thumbnail after reload; materials keyboard Space activation and Rest are Good preserving a marked exception/note; owner cancellation of a pending leave request and reload. See `supplemental.json`.
- 14 embedded daily-tool views pass at 390/1366px: bridge readiness and user identity, hidden header/sidebar/tabs, zero sidebar offset, fixed savebars at bottom zero, no document overflow or console errors. See `embedded.json`.

## Limits and classification

- This is targeted daily-tool coverage, not a claim that every application route was retested.
- Embedded WebView behavior is simulated in Chromium; no physical Android/iOS device was used.
- Local PHP is 8.3. The configured GitHub workflow uses PHP 8.1 and must pass at the committed head before phase completion.
- No-JS login is intentionally unsupported by the existing JSON authentication endpoint; the visible enable-JavaScript message is verified.
- Harness-only corrections: the noscript assertion now reads the rendered paragraph directly, and the materials native-submit selector excludes buttons associated with the separate goodForm. These were not application defects.

## Representative screenshots

Before/after pairs use the `before-` and `after-` prefixes:

- `anonymous-login-1366.png` and `anonymous-login-390.png`
- `teacher-attendance-390.png` / `teacher-attendance-1366.png`
- `teacher-observe-390.png` / `teacher-observe-1366.png`
- `teacher-materials-390.png` / `teacher-materials-1366.png`
- `driver-leave-390.png` / `driver-leave-1366.png`
- `driver-trip-390.png` / `driver-trip-1366.png`

Fourteen observation/materials/leave captures were refreshed after final disclosure/date adjustments. Embedded screenshots are under `after/embedded-*.png`. Native fallback screenshots are `nojs-*.png`; real workflow screenshots use `flow-*.png`.
