# CRM automation API authentication audit

Reviewed on 5 December 2026 for Calm Classroom Admissions. The four HTTP 401
responses in the redesign findings are expected authentication failures for
automation endpoints, not broken pages for a signed-in school administrator.

All four routes read `X-Lead-Secret` and compare it with the nonempty
`app_settings.wacrm_sso_secret` using `hash_equals()`. A missing configured
secret, missing header or wrong header returns HTTP 401 with
`{"error":"unauthorized"}` before the endpoint reads or changes lead data.
An ordinary web session, including an admin session, does not satisfy this
separate API credential check. This redesign leaves that boundary unchanged.

## Endpoint contracts

| Endpoint | Intended use | Existing method and write behavior | Safe authenticated audit request |
| --- | --- | --- | --- |
| [attention.php](../../crm/attention.php) | n8n feed for post-visit and quiet-lead reminders, then acknowledgement | GET reads the feed. POST with acknowledgement IDs updates reminder timestamps. The implementation sends other non-POST methods through the read branch too. | GET without acknowledgement payload: read-only feed. |
| [dedupe.php](../../crm/dedupe.php) | Archive duplicate leads for a phone while retaining the selected lead | The comment describes POST, but the implementation does **not** enforce POST. It accepts `phone` and `keep` from query parameters or form fields, so a valid authenticated GET with those arguments can archive matching rows and append audit entries. | GET with **both required arguments omitted**: HTTP 400 before any lead query or write. |
| [dedupe_all.php](../../crm/dedupe_all.php) | Inspect duplicate groups and optionally merge them | GET scans and returns `mode: "dry-run"`. Only POST with a truthy JSON `apply` enters the merge branch; that branch moves related records, backfills fields and archives duplicate shells. | GET with no body: read-only dry run. |
| [lead_summary.php](../../crm/lead_summary.php) | Store the n8n bot's WhatsApp conversation summary on a matching lead | Intended JSON body contains `phone` and `summary`; form input is the fallback. There is no explicit method restriction. A valid payload can update the summary and timestamp, so a GET carrying a JSON body must not be assumed read-only. | Request with no payload: HTTP 400 before any lead lookup or write. |

The existing method differences above are documented rather than silently
changed as part of a visual redesign. No acknowledgement, deduplication apply,
valid single-phone deduplication or summary update is needed to verify the
authentication boundary.

## UI reference search

A repository-wide static search for all four endpoint basenames across PHP,
JavaScript and HTML found no production navigation link, form action or
browser fetch targeting these endpoints. The shared navigation and Admissions
board/list use the ordinary session-authorized pages instead.

The matches outside the endpoint files are references rather than UI calls:

- [crm/view.php](../../crm/view.php) mentions `attention.php` in a comment
  explaining when the post-visit reminder clock starts.
- [crm/smoke_internal.php](../../crm/smoke_internal.php) references the
  `dedupe.php` predicate in regression-test comments.
- [migrate_029_wa_summary.sql](../../sql/migrate_029_wa_summary.sql) documents
  the bot summary endpoint as the source of stored WhatsApp summaries.
- [admissions-automation.md](../admissions-automation.md) describes the
  scheduled n8n integration. Its earlier planning text names
  `/crm/api/attention.php`; the implemented route in this repository is
  `/crm/attention.php`. There is no `crm/api/attention.php` file. This stale
  planning reference is not a live UI link or proof of a deployed workflow's
  configuration.

The source describes intended n8n/bot and maintenance usage. This audit does
not claim that external n8n workflows were executed or that their deployment
configuration was inspected.

## Local HTTP verification

The local QA matrix passed all 18 assertions using synthetic data. Each of the
four routes returned HTTP 401 for an anonymous request, a real admin web session
and a wrong API header. An ephemeral local valid header produced:

- `attention.php`: HTTP 200 with the expected reminder-feed fields.
- `dedupe_all.php`: HTTP 200 with `mode: "dry-run"`.
- `dedupe.php` without `phone` or `keep`: HTTP 400, required-arguments error.
- `lead_summary.php` without a payload: HTTP 400, required-fields error.

CRM family, touchpoint and audit checksums were unchanged after these safe
probes. The temporary local setting's original value and timestamp were
restored exactly. The sanitized [HTTP evidence](phase-5-admissions-evidence/api-auth-audit.json)
is retained with the phase QA artifacts; it
contains status codes, response-shape checks and validation messages, without
secret values or session credentials.

Endpoint handlers, authentication rules, method handling and live secret
settings remain unchanged by this redesign. The four original 401 findings
therefore need no UI authentication bypass or weakened API credential check.
