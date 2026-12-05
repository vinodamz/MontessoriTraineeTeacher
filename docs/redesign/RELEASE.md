# Calm Classroom release readiness

Pre-merge validation recorded on 5 December 2026. This release combines the
nine reviewed phase PRs, #218 through #226, into one production change.

The completed design covers shared components/navigation, permission-aware
search, persona homes, daily tools and login, Students, Admissions, Staff,
Money and Tasks. It includes an original generated Montessori illustration
and locally hosted Chart.js. Related LG repositories and their integration
contracts are documented in [Phase 1](PHASE_1.md).

Application source tested: `c846ac0fbd12d9e3cf04a8a3ddaa62aa1929dadd`.
The release preparation adds this record and sanitized test outcomes, and
removes one trailing blank line from an earlier evidence log. Application
files, migrations, authentication, deployment scripts and native handoff
contracts are unchanged by release preparation.

Final cumulative validation passed: 78 browser checks, 33 scoped HTTP/access/
search checks, the configured regression suite, native MariaDB checks and
the workspace bridge suite. All 464 tracked application files remained
unchanged during testing. See [the final report](release-evidence/REPORT.md),
[structured results](release-evidence/summary.json) and
[command summary](release-evidence/ci-summary.log). Phase reports retain the
focused workflow and regression coverage.

The owner confirmed current recoverable database and private code/config/
uploads backups. The previous live revision is
`bb0291925c58c65bb7e9f83ebbe03effdd531725`; the latest migration remains
`migrate_081_bot_messages.sql`. There are no new migrations or dependencies.

The release PR must pass its own CI before merge. After merge, record the
resulting main SHA and verify that exact revision using the existing cPanel
deployment workflow and GET-only production checks from [CICD.md](../../CICD.md).
Authenticated write workflows run only against the isolated synthetic database.
Embedded validation uses Chromium simulation, not physical Flutter devices.
Later-phase screenshots and detailed fixture logs remain in the private
workspace; their publication-safe summaries are included here.
