# Pending abuse-report warning: decision input and proposed continuation boundary

Status: first increment of #183, separate from dev.11 release. The new read-only
helper is deliberately not connected to a live redirect until the interstitial
and its bypass/disclosure cases are qualified together.

## Report decision

`phurl_link_has_unresolved_reports(int $linkId)` reads the existing accepted
report queue using a bound stored link ID and a limited existence query.
Pending and reviewed reports both remain unresolved. A warning goes away only
after every report is explicitly resolved, and a new accepted report reopens
it. No extra flag, schema change, automatic moderation or personal data is
introduced. The existing link-id index scopes the query and the existing
10,000-row queue cap bounds worst-case inspection; benchmark the actual
lookup before adding it to the hot path. A query failure must not permit an
unqualified redirect: database helper already returns unavailable. Do not
treat repeated reports as proof of abuse, or allow a report about one link
to affect other links to the same destination.

The current quarantine, expiry, permanent deletion, local destination
policy and link password remain independent stronger checks. The helper
does not change or bypass any of them; the production call site is
intentionally deferred. Test fixtures use a real DB transaction and verify
multiple reports, reviewed state, one resolved report, complete resolution,
reopening, unrelated link isolation, unchanged alias/code eligibility.

## Proposed warning implementation

1. `go.php` must use the existing `get_link` eligibility first, then the
   pending decision. If unresolved, serve a neutral first-party warning
   (HTTP 200, no-store, noindex, no external fetch or redirect); HEAD returns
   matching status/headers, no destination Location. It must never show the
   long URL, report detail or category. Never alter owner or alias.
2. A deliberate POST to the existing same-origin password gate is preferable
   to adding a new public route. Form contains only the canonical short
   identifier, existing session CSRF token and affirmative confirmation.
   Do not offer a query-string bypass or cacheable approval cookie. For
   protected links include the existing password input in that form
   and require the correct password in the same request; do not store or
   echo the plaintext password or use a temporary bearer URL. Cancel returns
   to a benign local page. Limit any bypass consent to that single request,
   check it against the actual link/report state, and consider binding it to
   a short-lived session nonce + link ID/report generation if replays or
   newly accepted reports otherwise cause ambiguity. Strict policy (if
   approved separately) does not offer continue at all.
3. Re-read eligibility, password state, pending reports and the canonical
   stored link immediately before sending the destination redirect. Require
   explicit confirmation for outstanding unverified reports only; if
   authorization changes (e.g. password, deletion, expiry, quarantine,
   reputation) refuse or request fresh credentials. The password gate must
   not resolve an unprotected link on GET without rechecking report status.
   Do not keep a permanent approval or use an owner/admin bypass.
4. Public stats HTML and authenticated API currently include the original
   destination for ordinary links. A pending warning must not become
   bypassable via those surfaces; coordinate with #36 before shipping.
   Preserve existing owner/statistics scopes, and select a consistent
   pending-state redaction/warning design for nonowners. A future
   destination preview must use the same policy. No hidden URLs in
   HTML attributes, JSON, JS, or QR (short link only).
5. Existing moderation review and resolve are authorized audit actions;
   review alone must not clear the warning, and quarantine takes precedence
   over unresolved reports. Update report intake copy, moderator queue
   descriptions, and owner dashboard status without exposing report details
   to owners or visitors. Minimize changes to existing abuse rate limits.
   Public neutral confirmation should remain unchanged; rejection and missing
   or tombstoned link submissions must not create a warning.

## Acceptance before activating production call sites

Extend `tests/reports.sh` with synthetic reports using the actual public
submission, admin review and resolve forms. Test alias/code, GET and HEAD,
CSRF-less/wrong-method/malformed/forged acknowledgement, and deliberate
continue for a reported link. Test protected link with wrong then correct
password; direct access to password endpoint must not skip warning. Assert
no destination marker or reporter detail in warning, no external assets or
automatic navigation; no click increments until a genuine confirmed
redirect. Exercise two reports with one resolved, reviewed not resolved,
all resolved, then a new report. Simulate concurrent report acceptance,
resolution, quarantine, password change and deletion during the warning
workflow: following a committed stronger decision is forbidden. Use only
`example.invalid` targets and never follow destination redirects. Verify
no report is added for invalid/rate-limited/unknown rejected submissions,
and no site-wide warning or destination leak in HTML/dynamic/API
statistics. Preserve the ordinary no-report 302 + headers and measure
native redirect throughput/p95 with the added lookup. Qualify existing PHP
8.4/8.5, native, browser and security gates. No production site data.

This change supplies only the isolated decision service and its DB fixtures;
no runtime warning screen, acknowledgement or behavior change is claimed.
