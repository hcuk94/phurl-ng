# ADR proposal: multiple short-link domains, one canonical account origin

**Status:** proposed; design and qualification contract for [#116](https://github.com/hcuk94/phurl-ng/issues/116). Based on dev.11 master `102d14bf5b053b69b2866edde655b2d8fbf43199`. No runtime behavior, schema, DNS, certificates, deployment or external provider changed by this ADR.

## Scope and security boundary

An installation owner can provision additional short HTTPS origins, enable them in
Site Administration and offer a domain dropdown when creating a short link.
Keep **one application, database, owner namespace and canonical account origin**.
A domain choice is a presentation preference for the link that is returned and
copied, not a new permission or tenancy boundary. Do not implement customer
arbitrary domains, wildcard tenant routing, domain-scoped custom alias reuse,
or cross-domain authentication in this feature.

The current implementation already separates the configured absolute HTTPS
`site_url` from most request information. It does **not** yet support serving
another origin safely:

- [URL policy](../includes/UrlPolicy.php) uses `PHURL_SITE_ALIASES` as a
  *self-destination denylist*, including conservative canonical host variants.
  It is not a verified issuance allowlist.
- [Create API](../api/create.php) uses a locked global code/alias allocator and
  returns `site_url` for newly allocated and reused links.
- [Browser submission](../includes/themes/default/phurl.js) deliberately
  rejects an origin different from the current origin. The native
  [shorten form](../includes/themes/default/forms/shorten.php), copy and QR
  outputs need the same narrowly scoped, server-approved origin contract.
- [Public link entry point](../go.php) uses the same global lookup,
  moderation/reputation and expiry rules, but the current
  [shared bootstrap](../includes/functions.php) unconditionally starts a PHP
  session. Its protected-link password UI and statistics routes are
  origin-relative. Simply adding DNS aliases to the existing app would expose
  more account surfaces and problematically broaden that session lifecycle.
- The supported private [Nginx frontend](../docker/experimental-alpine/nginx.conf),
  [Apache comparison config](../docker/phurl.conf), and
  [development router](../scripts/router.php) contain explicit entry-point
  allowlists; these must not be replaced by broad PHP routing. The existing
  [deployment guidance](deployment.md) requires an external trusted HTTPS
  ingress; the internal frontend is not itself a public TLS authority.

## 1. Define configured, selectable and retired origins separately

Use two independent gates. A deployment-owned, bounded map of stable opaque
identifiers to exact approved additional HTTPS origins is supplied by the
operator, alongside matching ingress configuration. This binds routing to
infrastructure the operator actually controls. Separately, an authenticated
site administrator reviews that map and explicitly activates each origin in
the database; optional display labels are bounded plain text. Only the
intersection of deployment-approved and administrator-active records is
selectable. Ordinary users cannot submit a URL as a domain. On upgrades the
map and active registry are empty by default.

For the first implementation, an additional origin is exactly
`https://<ASCII DNS hostname>` (implicit port 443). Normalize DNS case and
reject trailing dots in issuance configuration, whitespace, non-HTTPS schemes,
credentials, paths (other than an optional root slash normalized away), query,
fragment, backslashes, control characters, IP literals, ambiguous numeric
hosts, localhost, wildcards and non-DNS names. For IDNs the operator supplies
an ASCII A-label/punycode name, not an arbitrary Unicode host or display label
used as authority. Reject duplicates after normalization including conflicts
with the configured canonical authority. Retain existing validation and
non-default port behavior for the **canonical** HTTPS origin. Never infer an
allowed host or origin from suffix, substring, de facto DNS resolution,
`Host`, `X-Forwarded-Host`, `Forwarded`, `Referer`, or a supplied URL.
Use a fixed upper bound initially (for example, 32 active additional origins)
and fail closed on malformed or inconsistent configuration. The final option
format and config name should be implemented in the isolated validator PR,
not prematurely treated as an existing feature.

The deployment operator must establish control of the exact domain, arrange
DNS pointing at the intended ingress, provision/renew a trusted certificate
for that name, validate HTTPS and routing from a trusted operator workstation,
and explicitly attest successful preparation before enabling the domain. There
is no automated proof or arbitrary network/DNS/HTTP fetch from Phurl. A browser
submission or a successful database update does not establish domain control
or TLS readiness. In the first release certificate provisioning and renewal
remain operator responsibilities, including expiration monitoring. Optional
automated DNS ownership verification would be a separately reviewed design
with pinned provider credentials and bounded interfaces.

A registry record keeps a stable origin ID, normalized HTTPS origin, pending,
enabled or retired state and optional bounded display label. Pending is not
selectable or allowed to serve live link records; an operator can test only
its isolated HTTPS readiness and synthetic test routing before activation. Never repoint the same
ID to another hostname and never recycle a retired origin ID. Deactivation
stops issuance; continue serving already-issued links on the retired domain
under operator control whenever possible. An origin missing from deployment
configuration is unavailable rather than silently selectable. Before actually
releasing domain control, retire it, assess outstanding links and announce
the operational consequences: external clients who follow links after the
domain is transferred may reach somebody else's infrastructure, which cannot
be prevented by this application. No app-side redirect or verification can
guarantee ownership after relinquishment. Preserve the retired registry
entry and identifier tombstones; do not silently reissue or rewrite a link.

## 2. Separate account and redirect traffic at an explicit trusted ingress

The canonical `site_url` is the only login/signup, admin, account settings,
MFA/passkey, password reset/email link, API, bookmarklet, public creation,
statistics, reporting and protected-link password origin. All forms and
requests on this surface stay same-origin; no cross-origin XHR, CORS allowance,
return-to parameter, account cookie copying or credential forwarding. The
canonical name is the single relying-party boundary for [#177](https://github.com/hcuk94/phurl-ng/issues/177)
(WebAuthn); separately review any later canonical-origin/RP-ID migration.
Do not allow a routine site-setting edit to collide with an alternate or
retired origin or to bypass the reviewed canonical-origin migration procedure
once additional origins or credentials exist.

On the outer HTTPS ingress, use exact TLS virtual hosts, reject unknown/
ambiguous authority or domain mismatches on the default vhost, and ensure that
requests for additional origins enter only a private redirect-plane listener.
Do not automatically make every domain pointing to the same IP a served
domain. Trust only the ingress transport; strip/overwrite client-supplied
forwarded host, scheme and routing metadata. Use separate server-selected
listeners or equivalently isolated immutable ingress routing metadata
(e.g. a fixed backend parameter, never a request header interpreted as a
role) to distinguish canonical and redirect planes. The private backend must
not be publicly addressable; trust cannot arise just because a request claims
a proxy's name/address or sets a header. Preserve the existing trusted source
address and country policies, and keep quota aggregation instance-wide.

For each additional enabled or still-deployed retired origin:

| Request | Behavior |
| --- | --- |
| Exact valid short code / custom alias, GET or HEAD | Resolve the same global record via existing policy, independent of the domain preference. Unprotected eligible link returns the existing 302 destination; GET counts once by immutable code, HEAD does not. No query or credentials forwarded. |
| Eligible protected link, GET or HEAD | 302 to configured canonical `/password.php?alias=<validated identifier>`; never display a password form on the alternate origin. Recheck authorization, expiry, moderation and reputation at the canonical password entry point, as today. No click is counted until existing resolution succeeds. No open return URL or caller query forwarding. |
| Valid stats suffix `/code-`, GET or HEAD | Fixed canonical absolute location containing only validated identifier and stats suffix; canonical handler makes all visibility/ownership decisions, including [#36](https://github.com/hcuk94/phurl-ng/issues/36). Do not reveal stats, existence or owner on the alternate origin. |
| `/` | Optional fixed safe canonical home redirect, no query propagation, or a minimal no-cookie information response. |
| Other path, malformed encoded path, non-GET/HEAD | Reject by explicit route/method allowlist. No account, API, theme, report or PHP entry point routed or rendered for alternate origins. In particular never send a 307/308 of a credential-bearing POST to another host. |

The redirect-plane PHP entry must not start, read or issue a session, accept
a browser CSRF token, render current templates or accept a bearer token. Add
a small reviewed stateless bootstrap/entry point first and share the existing
link lookup, protection and redirect checks; do not copy divergent URL
validation or moderation logic. Strip `Cookie` and `Authorization` at
the redirect ingress before reaching the application, and assert that
`Set-Cookie` is absent on every alternate-domain response. Canonical cookies
remain Secure, HttpOnly, SameSite=Lax and host-only (no `Domain` attribute);
sibling origins must not be able to obtain account sessions even when clients
present forged cookie/bearer headers. Host-only alone does not stop a hostile
sibling from tossing a parent-domain cookie with the same name. Before enabling
sibling origins, qualify a canonical \`__Host-\`-prefixed session cookie
(Secure, path /, no Domain) with an explicit reauthentication transition, or
restrict the first supported deployment to entirely separate registrable domains
under operator control. Do not broaden session cookies to a parent domain for
convenience. Keep
`Cache-Control: no-store`, `Referrer-Policy: no-referrer`, no sensitive
URL logging and existing redirect restrictions. Never weaken those boundaries
to avoid a proxy change.

Treat all canonical, approved, retired and existing `PHURL_SITE_ALIASES`
host identities as self-destinations across ports for create, edit and
resolve. Existing host canonicalization (including conservative www variant
blocking) remains; denylist membership alone never grants issuance or serving.
On incomplete/malformed registry, fail closed for newly selected origins
and destination evaluation; no outgoing probe is used. If an existing link's
destination becomes a new self-origin, reject it under existing self-loop
policy until reviewed instead of recursing. Coordinate other non-public
destination checks with [#96](https://github.com/hcuk94/phurl-ng/issues/96)
without redefining destination syntax.

## 3. Allocation, API and UI contract

Keep the global, case-sensitive code/alias allocator and immutable tombstone
model. A custom alias already in use or reserved on any domain is unavailable
on every domain. Expiry, password, moderation, deletion, ownership, reports
and statistics use the same code and record irrespective of hostname. A
retired origin is not a new alias namespace; moderation or account deletion
must not be bypassable by using a different hostname.

Introduce a nullable `preferred_origin_id` link field referencing the immutable
registry (or equivalent normalized relation after schema review). Null means
canonical and is the default for every current and imported legacy link.
Persist selection in the same locked, transactional creation as code/alias,
owner, password and expiry. Explicitly match the requested preferred origin in
authenticated default-mode duplicate reuse: requesting a different origin may
allocate another global link, but must not silently change a previous link's
preferred origin or reveal another account's records. Match on the same
owner, destination and unprotected eligible state as current code; preserve
canonical-only legacy requests. Resolve/deactivate contention needs explicit
lock ordering with the allocation guard and rechecked registry state before
commit; a stale dropdown selection must not issue a removed origin. A success
response is emitted only after storage commits.

Offer a labeled native form select and equivalent API parameter
`origin_id` with an omitted/default canonical value; only approved active
origin identifiers can be parsed, not raw URL/host strings. The canonical
sentinel is a reserved fixed token and not a database-generated ID. Unknown,
disabled, malformed, array-shaped or oversized fields receive a documented
compatibility-safe invalid-selection error; do not silently fall back. A
configuration/database failure remains a generic failure. Preserve old form
and bearer clients (no parameter => canonical result). Keep existing HTTP
status and error envelopes, choose an unused error code against the actual
target branch incl. #107, and add examples to [API documentation](api.md).

Generate every absolute short URL centrally from the trusted registry's
normalized origin and the stored case-sensitive alias or code. Never use
request host or a client-supplied absolute URL. Native result, JSON result,
QR, copy, account inventory links and stats API should use this same
presentation origin; all management/statistics navigation goes canonical.
Historical links without a preferred origin still render canonical as before.
Existing links on a retired but retained origin are labeled as retired
(no new issuance); if ingress/TLS is unavailable, never present the old
origin as currently usable, or silently claim a newly formed canonical
URL is the previously published link. Offer the canonical global link
explicitly as an alternative when eligible.

The existing browser's same-origin response guard is intentional. Change it
only alongside an exact server-rendered allowlist and selected-option check:
a returned URL must have HTTPS, contain no credentials/query/fragment, agree
with the exact **selected** configured origin, and have the expected short-code
path syntax. Treat the value as data and escape or set text/URL properties;
reject arbitrary cross-origin responses and unexpected scheme/authority.
Same-origin requests with CSRF, current credential rules, redirects rejected,
local assets, copy/QR accessibility and no-JavaScript submit behavior remain.
Do not remove the browser guard as a standalone fix.

## 4. Migration and rollback

After ongoing schema changes (#36, #85 and #177) are coordinated, allocate
the next free numbered additive migration, not an assumed schema version.
Keep the previous migration definitions/stamps immutable. The reviewed
migration adds a bounded origin registry and the nullable link preference
field with appropriate integrity/lookup constraints; current identifiers,
owners, tombstones, moderation/report references, dates and analytics rows
are untouched. A missing or unavailable registry is never an implicit
authorization. Update fresh installation, first-admin/bootstrap, legacy
imports and migration verification together; legacy imports receive null
preferred-origin values, never synthesized verified domains.

Rehearse partial DDL failure/restart and v0/v1/v2/v3 (and any intervening
versions) upgrades to the actual new version. Use the existing maintenance
and backup/restore procedure, a pre-upgrade backup, test disposable data on
the exact supported PHP/MariaDB runtime, keep version gate strict and do not
downgrade schema in place. Phase rollout: establish canonical ingress and
test no-origin defaults, deploy additive support while no secondary origin
is enabled, provision/test TLS privately, approve exact domain on operator
map and admin registry, then make it selectable. Back out by disabling new
issuance while retaining control/routing of previously published domains.
A full application rollback requires supported prior runtime plus verified
pre-upgrade snapshot under stopped traffic; if new links were issued,
reconcile or explicitly account for those records (including tombstone/
moderation changes) before accepting loss from rollback. Never simply serve
new database rows from an unqualified old application. Retain the operator
configuration and registry metadata with the verified backup; if restored
configuration diverges, do not re-enable issuance until reconciled.

## 5. Focused implementation sequence

1. Pure PHP origin validator, exact identity/issuance policy and formatter
   with hostile-input/normalization vectors; no live activation, routes,
   migration or dependency. Validate against canonical and preexisting
   denylist examples. Review config grammar, max bounds and error contract.
2. Explicit ingress/redirect-plane isolation and stateless bootstrap.
   Reuse existing redirectability and click accounting. Configure a
   disposable two-domain HTTPS fixture only; keep selectable registry empty.
3. Add assigned numbered migration, registry service/admin CSRF-controlled
   activation and immutable history, with verified operator configuration.
   Address stale selection/disable and allocation concurrency independently.
4. Add optional native form/API selection, browser/QR/copy and presentation
   contract. Reconfirm protected and private stats/recovery routes, rollback
   docs, and all supported styles. Keep inactive on existing installs until
   a separate operator-provisioning decision.

**Acceptance contract (synthetic fixtures, no public domains, no live
credentials or outbound provider calls):**

| Test group | Concrete assertions |
| --- | --- |
| Exact origins / config | Accept two approved names such as `https://a.short.example.invalid` and `https://b.short.example.invalid`; reject HTTP, URL userinfo, encoded host, illegal DNS label, control/whitespace, suffix lookalike, port, path/query/fragment, wildcard, duplicate normalized identity, invalid array, numeric/IP and retired/pending ID. No URL/destination DNS lookup. |
| Ingress / TLS | Isolated proxy with locally trusted CA and exact SAN certificates for canonical/alt names; unknown hostname, malformed or duplicate Host, TLS name/target mismatch, sibling/suffix lookalike, injected Forwarded and X-Forwarded-Host cannot select routing role or cause output to reflect attacker authority. Direct backend not externally reachable; untrusted internal requests cannot select alternate role from headers. No cache or client credentials passed by alternate vhosts. |
| Route/credential isolation | GET/HEAD accepted only for declared paths; encoded slash/dot/double encoding, alternate /admin, /admin/login.php, /api/create.php, /password_reset.php, dynamic stats, arbitrary PHP and malicious POST denied. No session row created or Set-Cookie returned for alternate success, missing, protected, stats, root or rejected requests, even with a synthetic canonical Cookie/Bearer header. Canonical sign-in/CSRF/recovery and API still pass; injected parent-domain cookie cannot override canonical session identity in the supported sibling-domain case. Injected origin must not influence MFA/RP identity. |
| Shared identity and policy | On canonical/alt A/alt B, identical code and alias resolve the same row; global alias conflict including case-sensitive and tombstone rules; quarantined, deleted, expired, self-destination and denied-reputation records unavailable on every origin. Protected link navigates to fixed canonical password form; wrong password never counts. GET redirect records exactly one click by code and HEAD none; stats/owner privacy preserved and no visitor domain or identity data added. |
| Selection/persistence | Canonical default works for legacy and omitted field; exact active ID creates and persists correct preferred origin, and duplicate reuse stays owner/origin scoped. Stale disabled/deployment-missing ID, malformed fields, external host input or registry write failure produce explicit failure, not a successful alternate link. Concurrent allocation, activation/deactivation and deletion maintain one namespace and stable registry identity. |
| UI / API / privacy | Real HTTPS browser tests across existing themes and native no-JS form; dropdown only shows configured+active choices, unknown ID rejected at server; result origin equals selected approved origin, exact code syntax, QR and copy match returned URL; fake malicious cross-origin/subdomain/userinfo response rejected. Account/inventory still uses canonical control plane. Statistics and password challenges redirect to configured canonical without attacker query data and no Referer to destination. Document privacy of multi-domain public names without adding per-origin visitor tracking. |
| Upgrade / recovery | Fresh and retained historical fixtures incl. legacy import with null origin, empty registry, old alias/password/expiry/owner/stats/moderation/report data unchanged; idempotency, partial failure, strict version refusal and verified complete restore on supported AMD64/ARM64. Disable issuance with old links still served; configuration mismatch safe; exact prior-revision rollback with verified snapshot and recorded post-backup change limitations. |

No prerequisite is implied complete by this ADR. Implementation/release
requires independent review, existing PHP, HTTPS browser, schema and
native restore workflows green on exact combined revision, and a verified
private operator ingress/TLS rehearsal. No publication or production
migration is authorized.
