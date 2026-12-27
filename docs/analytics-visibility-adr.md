# Proposed ADR: independent analytics visibility for owned links

**Status:** Proposed for maintainer review; no runtime, schema, deployment or version change in this ADR.  
**Scope:** First increment of [#36](https://github.com/hcuk94/phurl-ng/issues/36). Destination preview, analytics time-series and exports remain separate.  
**Reviewed baseline:** dev.11 combined master `102d14bf5b053b69b2866edde655b2d8fbf43199`.

## Problem and invariants

Currently `go.php`, `includes/stats.php`, `includes/dynstats.php` and
`api/stats.php` repeat the same link-password/owner check. An unprotected
link's statistics (including its original destination) are available to
any visitor who knows the identifier; authenticated API callers get a
similar view. Password protection is coupled to stats access. Changing
access to analytics must not alter the short link's redirect behavior,
owner, code or alias, destination, expiry, moderation, local reputation
decision, click counting, bearer credentials, or reserved tombstones.

The original destination is a separate disclosure boundary: simply
making protected-link analytics public with the existing HTML or JSON
payload would disclose the very URL a redirect password was intended
to protect. A link password protects application redirect access, not
encryption from an operator; that distinction must remain documented.

No new external resources, lookups, identity providers, visitor
identifiers, analytics records, raw IP retention or background jobs are
needed. The redirect hot path must not gain another query.

## Proposed stored preference

Add one enum column `urls.analytics_visibility`:
`legacy`, `private`, `public`. Normal owned creation writes
`private` atomically (including the bearer and no-JS browser paths);
guest-account creation writes `legacy` explicitly. Fresh schema default
is `private` as a fail-safe for future write paths. Do not infer ownership
from a submitted field: use the identity already authenticated by
`authenticated_api_key(true)` and confirm it belongs to an active
non-reserved user. The reserved anonymous account (ID 1) is never an
authenticated owner. Guest-created links retain the current legacy rule
and cannot use owner settings. Treat unknown preference values as private;
do not broaden access on malformed values.

All existing records, including old unprotected and password-protected
links, retain `legacy` mode through migration. This deliberately retains
their exact previous visibility rule until their real owner explicitly
chooses another mode. A preference selection can be changed to
owner-only or public by its owner; do not offer a new way to revert to
legacy. Clearly label existing legacy links and current behavior (old
unprotected links remain shared; old protected links remain owner-only).
Operators should audit existing sharing after upgrade and may ask owners
to select owner-only; do not silently privatize or publish historical links.
A documented opt-in bulk-privatization policy, if desired, is a separate
operator decision with no automatic launch change.

Existing default-mode duplicate reuse for the same authenticated owner
must return the existing link unchanged; a new API creation request is
not an implicit way to overwrite a saved sharing preference. Do not
include visibility in deduplication unless a separate reviewed API
contract requires it. The explicit historical import command should
record imported links as legacy (to retain historical behavior), document
that visibility, and preserve imported aliases and counters. Confirm this
choice during review rather than accidentally inheriting a default.
Tombstone deletion should reset preference to private and continue
clearing the existing sensitive fields, without allowing alias reuse.

### Proposed next migration (reserve v4 only after coordination)

Do not edit immutable migrations 0001, 0002 or 0003, or bump the
application VERSION on this feature branch. If another approved next
migration lands first, rebase and use its next contiguous version.

Proposal: `0004-link-analytics-visibility.php` with the runner's existing
migration-specific pending-state validation. The source must be exactly
the v3 manifest. Add the column with default `legacy` to retain every
existing row; change only its default to `private` before stamping v4.
No UPDATE of application rows is necessary. On MariaDB these DDL
operations may commit independently; a restart must recognize only
(1) exact v3, (2) exact v4-shaped column with the legacy default and
all records legacy, or (3) the same column with the private default
and all records still legacy. Verify the expected source/target manifest
and actual column default explicitly (the existing Inspector verifies
type and nullability, not default). Refuse nonlegacy values in an
unstamped partial migration, unknown schema/index drift, newer or
inconsistent history, unrelated tables and unsupported constraints.
The runner alone stamps history after postconditions pass. Use
`phurl3db.sql` for the matching v4 fresh schema and history.

Preserve the old schema and data fixtures as frozen fixtures. The
migration CLI and explicit admin maintenance UI should keep their current
backup, fresh-auth, CSRF, provenance and offline prerequisites. Startup
continues to refuse old or partially upgraded databases. No migration
is applied during normal link/statistics requests or automatically on
container startup. Rollback is a matched pre-upgrade runtime and verified
backup restored under maintenance, not an older binary serving a v4
database or editing migration stamps. Reconcile any changes made after
the backup before restoring service.

## Authorization and disclosure contract

Use one PHP policy service/helper for HTML, the dynamic JSON endpoint and
authenticated stats. It receives an eligible link from `get_link()` and
the authenticated stable account key (or no viewer key), not the
supplied token, user ID or request fields. Ownership uses the existing
stable `urls.api` / account `apiKey` equality, not a rotatable bearer
secret, display name or administrator role. The browser session and
bearer authentication paths already reject suspended/reserved accounts.
Recheck authentication and visibility on each request; do not rely on
hidden controls or a prior successful page load.

A missing or ineligible link always denies (expired, deleted,
quarantined, reputation-blocked, invalid or nonunique identifier).
For an eligible link:

| Stored mode | Link has password | Active owner | Anonymous HTML/dynamic | Other active account HTML/dynamic and bearer API |
| --- | --- | --- | --- | --- |
| legacy (including guest links) | no | full | public | public |
| legacy | yes | full | unavailable | unavailable |
| private | no or yes | full | unavailable | unavailable |
| public | no | full | public | public |
| public | yes | full | aggregate only; destination hidden | aggregate only; destination hidden |
| invalid/unknown | no or yes | full | unavailable | unavailable |

An admin who is not an owner gets the same normal stats result as another
account (existing authorized administrator URL listing remains separate).
A visitor entering the redirect password still does not become the
account owner and receives no private analytics access. API calls still
require a valid bearer credential and consume the normal quota; the
table's anonymous column never turns the API into an anonymous endpoint.

"Full" means current owner details and owner country scope. "Public"
retains the existing public stats fields and country scope. "Aggregate
only" keeps a canonical short URL, total and region counts, but omits the
long URL everywhere, including links, text, HTML attributes, data
objects, script state and API JSON `data.url`. Keep existing unprotected
public and owner API contracts; omission only applies to the new,
explicitly shared protected-link state, which previously could not be
accessed by another account. No credentials, password hashes, keys or
visitor identifiers are exposed in any response.

Wire the policy once in `go.php` before the header/renderer so rejected
HTML gets exactly the existing unavailable response. Pass the authorized
link/decision into `includes/stats.php` and do not make a separate
conflicting authorization decision there. Preserve its direct-entry
guard. Apply equivalent checks before querying counts in
`includes/dynstats.php` and `api/stats.php`; retain existing status/error
formats (HTML and dynamic 404; bearer 404/error 09, unauthenticated 401,
rate-limited 429). Private, deleted and missing identifiers must use
indistinguishable denial status/body and cache behavior within each endpoint.
Return `Cache-Control: no-store` on all stats responses and
`X-Robots-Tag: noindex, noarchive` for stats, including owner views.
Keep the location/country scope restrictions; never grant full owner
scope to public viewers. Do not introduce any preview or automatic
navigation through the original destination.

If a user's access is revoked while a stale statistics page is open, a
new dynamic poll must deny or downgrade the display. Extend the present
404 polling cleanup to remove sensitive displayed counts/data, destination
and owner controls; an explicit server-side disclosure Boolean lets a
still-public view remove a long destination when password protection
changes. Dynamic refresh must not introduce previously hidden
destinations. Already disclosed information cannot be recalled from
another person's browser; these controls apply to subsequent requests.

## Owner UI and edit boundary

Put an Analytics visibility panel beside expiry/password settings on the
owned active link's existing stats page, with plain choices "Owner only"
and "Public to anyone with this short URL." Show current effective
legacy behavior if applicable. Explicit confirmation to make stats
public should explain that click data is shared, and that for an
unprotected link the original destination continues to be visible.
Never imply an unlisted link cannot be shared or discovered.

Use the existing same-origin, CSRF-protected `POST /update_url.php`
boundary, an allowlisted scalar setting, exact authenticated owner scope
and a conditional update of an eligible, nondeleted link. Reject wrong
method, malformed preferences, missing confirmation for sharing, guest or
non-owner edits without changing state. Serialize with link deletion
using the existing transaction/row-lock conventions; revalidate
eligibility after the lock as necessary. Bind all values and redirect
with the current 303 canonical stats path. A setting save must not
update the password, destination, expiry or link identity. Likewise,
password/expiry changes must not rewrite explicit visibility. Revise the
password helpers and unprotect confirmation to describe redirect access
separately from analytics; legacy links retain the old coupled wording
where relevant. No new write API is proposed, so current bearer clients
create owned links private and owners may opt into public sharing from
their existing browser account.

## Qualification plan before runtime PR approval

Use synthetic `example.invalid` fixtures only, on disposable DBs and
isolated native/HTTPS containers. Assertions should test actual response
status, body, headers and persistence, not merely presence of a form:

1. **Authorization matrix:** two independently authenticated normal
   accounts, administrator not owner, guest with/without guest creation,
   unauthenticated visitor and valid/invalid/expired/replaced bearer
   credentials. Test alias and generated code for every row above via
   HTML, dynamic JSON and bearer API. Compare denied HTML/dynamic/API
   bodies and statuses with a nonexistent link. Verify owner-only
   country details never appear for another viewer. Exercise malicious
   scalar/array input and wrong method, missing/invalid CSRF,
   nonowner/guest/public-without-confirm edits; verify persisted value
   unchanged. Test tampered/unknown preference fail closed.
2. **Disclosure and redirects:** use a protected destination with a
   synthetic unique path/query marker. Public protected stats show
   aggregate counts but never that marker in source, DOM, JSON or
   responses; redirect still requires correct password. Both HTML and
   API owner can see it. Password set/remove does not change explicit
   public/private mode; private unprotected redirects still work and
   public sharing never increments clicks. Missing/expired/deleted/
   quarantined stats deny all viewers; moderator reactivation restores
   only previously eligible behavior and never changes visibility.
   Compare before/after identifier, owner, expiry, password state and
   click count. Test the same-owner duplicate mode returns existing
   preference unchanged; a failed create never leaves a public row.
3. **Browser workflow:** from My URLs, use native controls (including
   without JavaScript) to switch private → public → private, reload
   and verify the setting persists. In an independent viewer session,
   use the short-link stats URL and its dynamic poll before and after
   each switch. Confirm no stale owner controls, destination or counts
   remain on denied refresh; password changes with public analytics
   do not reveal the protected destination. Verify local assets,
   accessibility and mobile layouts for existing themes.
4. **Schema/operations:** exact retained v0/v1/v2/v3 fixtures upgrade
   through numbered steps; preserve existing full application data and
   verify old protected/unprotected/guest effective visibility (not just
   schema shape). Compare original-column snapshots across migration
   and reruns. Test both recognized partial-v4 states, unexpected
   nonlegacy unstamped records, wrong defaults/shape, index drift,
   unknown history, exact fresh initialization and no automatic runtime
   writes. Rehearse admin-maintenance upgrades/restore using v3 backup
   including moderation/report history, plus v4 logical backup/restore
   with both explicit preferences and actual authorization/redirect
   checks. Ensure PHP 8.4/8.5, native AMD64/ARM64, backup/restore,
   browser and enforced security gates pass against exact candidate.
   Compare redirect benchmark/no added redirect database round trip.

### Integration touchpoints confirmed on the reviewed baseline

- `tests/schema-migrations.sh` and `tests/migration-ui.sh` build synthetic
  v1/v2/v3 states by dropping later tables/stamps and assert exact version
  3 in many places. Their v4 adaptation must also remove the new column
  when constructing earlier states; retain negative v3 tests and add
  genuine v3→v4 with both partial-v4 cases.
- `scripts/report-retention.php` currently requires MAX(version) === 3.
  Update to accept only the matching, fully verified current catalogue,
  still requiring immutable v3 report identity and refusing unknown or
  partial schema. Do not weaken archive/backup/prune safeguards.
- `tests/backup-restore.sh` exercises report retention as well as full
  dump equality and actual owner workflows; it must qualify both explicit
  visibility choices restored. `tests/schema-catalogue.php` should
  retain immutable earlier history and test the new manifest/stamp.
- `tests/http.sh`, `tests/browser.mjs`, and regional stats fixtures
  currently assume newly created unprotected owned links have public
  statistics. Change existing public-fixture setup to intentionally share
  those links via the owner form while adding separate default-private
  assertions. Do not merely alter expected 200s to 404s and lose actual
  geographic/QR/password/dynamic coverage. Preserve owner scopes and
  guest compatibility; inspect all other direct synthetic SQL inserts.
- Update `docs/api.md`, API help, operator security, schema lifecycle,
  deployment/backup instructions and examples for the real feature,
  retaining historical assertions about versions and earlier behavior.
  Review #107 owner inventory, #104 destination edits and #85 account
  deletion for the new column/ownership boundary before integration.

## Decisions requiring review

Approve the legacy compatibility mode (rather than retroactively changing
existing sharing), the protected-public aggregate-only response and
destination omission, and the historical import preference. Review the
next schema number and exact v4 rehearsal against the current base
before implementation/integration. If maintainers prefer that a
password always forces statistics private, explicitly document that
alternative instead; it is simpler but cannot provide independent
public analytics for protected links.

The destination preview is deliberately not implemented here. A future
separate design must present canonical host/scheme without copying
token-bearing path/query/fragment or auto-following/fetching any
destination, preserve moderation/reputation checks, explicitly constrain
IDN presentation and avoid making unsafe destinations clickable. It must
not leak protected/private destinations or record a redirect.

This is a reviewed-code-path proposal, not proof that a migration or
visibility feature works. Do not merge a runtime implementation until
the disposable acceptance suite and independent security/schema review
are green.
