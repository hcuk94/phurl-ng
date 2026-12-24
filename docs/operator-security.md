# Operator security, privacy and abuse controls

This guide describes the 0.1.0 development code, not a guarantee of security.
**Do not run a public Phurl-ng service on a development preview.** A URL
shortener's reputation depends on its operators as well as the code.

## Current defaults and boundaries

- Registration and anonymous browser shortening are disabled by default
  (`user_sett=00`). Leave both disabled for isolated testing. Public
  redirects remain available to anyone who has an active unprotected short
  URL; disabling anonymous creation does not make existing links private.
- Sign-in and state-changing browser forms use cookies and CSRF protection.
  Native account/link passwords are hashed with Argon2id. Login sessions
  and API credentials are not stored as raw tokens. Have a separate strong
  password for each account; use HTTPS and do not share credentials.
- Developer API keys are displayed once when generated/replaced. They are
  account credentials, not per-link access keys. Send them only in the
  Authorization header. A password change or reset revokes sessions/API key;
  replacing a key revokes the previous key without deleting owned links.
  Do not log credentials or include them in URLs.
- Create and authenticated stats share atomic fixed-hour account (default 250)
  and instance ceilings. Anonymous shortening, if explicitly enabled, also
  has guest-global and normalized source caps. Separate login, registration
  and protected-link attempt limits remain. App ignores forwarded headers.
  See [rate limits](rate-limits.md). These are not comprehensive distributed
  abuse prevention or substitutes for proxy controls.
- A normal account lists/manages its own links. Administrators can list
  site-wide links and permanently delete an unwanted link. Administrators
  can create privileged accounts, promote or demote other eligible accounts
  with password reauthentication, and suspend eligible users. Self-modification
  through user administration and changes to the reserved anonymous account
  are rejected. Suspension disables account sign-in/API access but **does
  not automatically quarantine the account's existing short URLs**.
- Redirects validate allowed destination syntax. HTTP(S) destinations are accepted by default; restricted plain-recipient
  mailto is explicitly opt-in; executable schemes and credentials in
  destination URLs are rejected. A scheme-less web address receives an
  HTTPS scheme. The shortener's own hostname is rejected. The server is
  not a destination crawler: legacy external preview, URL checking and
  region lookup were disabled. An optional local DNS denylist rejects creation and returns neutral 404
  for existing blocked links without counting clicks or fetching destinations.
  Removing a rule may restore eligibility. It does not screen content,
  IP literals, mailto or redirect chains. Allowed does not mean safe.
- The redirect is temporary (HTTP 302, no-store), not a permanent redirect
  cache. Keep caches and intermediate proxies from bypassing expiration or
  password changes. Unknown/deleted/expired links return 404; private
  statistics also deliberately return a non-disclosing 404.
- Password-protected link destinations and statistics require special care:
  the redirect password gates access to the destination, and its statistics
  require the owning account. It is not encryption of the stored destination;
  administrators can see destination URLs in the site-wide URL list and the
  database operator has access. There is no separate private-statistics
  setting for otherwise public links yet.

## Handling an unsafe or unwanted link during evaluation

Use synthetic reports/links only. Do not visit suspected destinations.
The public Report abuse footer accepts exact code/alias, category and
bounded optional details; no address, contact or secret is requested.
Confirmation is neutral for unknown/deleted identifiers. The limit is
5/source and 100/instance per 15 minutes, derived from REMOTE_ADDR, with a
hard cap of 10,000 retained reports including resolved. Cap/unavailable
service rejects rather than silently accepting. Administrators can review
and resolve reports with actor, UTC and reason. Reports never automatically
block links.

For temporary removal, Site Administration → Link moderation: inspect
destination as text, enter a reason and confirm quarantine or reactivation.
This preserves owner, alias, password, expiry and counts. Quarantine blocks
redirects, protected-link routes and stats. Expired/deleted links are not
resurrected by reactivation; the local DNS denylist remains independent.
Quarantine is link-specific, not a global prohibition of a destination.
Permanent deletion clears destination, owner, password and counts and
reserves identifiers, retaining moderation history. Suspension does not
quarantine links. For appeals use Other safety concern / appeal in the
report form without personal details. Operators need an abuse contact,
private access and retention/backup plan; no automatic purge or external
escalation exists. See [schema lifecycle](schema-migrations.md).

## Privacy and retention

Report details and audit reasons can contain sensitive text despite warnings.
Restrict access and backups, monitor the report cap and establish retention.
Report rows do not request or store raw source/contact fields.

- Short links store the destination, including any path/query/fragment, as
  entered. Unprotected link stats reveal the destination and counts to
  anyone with the stats URL. Do not create links for secret-bearing URLs,
  personal tokens, documents with private share tokens, or internal systems.
  Do not include such data in bug reports.
- New clicks use aggregate counts without regional lookups, forwarded raw
  visitor IPs or third-party charts. Historical country aggregates may be
  displayed if already present. Counts are visits, not unique people;
  GET-based crawlers and link testers can increment them, while HEAD
  redirects do not. Referer policy is no-referrer.
- New records leave legacy IP fields empty in the shown creation/login/reset
  paths. Rate-limit bucket identities are hashed and expire; hashing does
  not in itself make an identity anonymous. PHP and database session/reset
  data still need protection. Database sessions are valid for up to 24 hours
  and are cleaned during related activity; reset links are valid for one hour
  and outstanding tokens are replaced or revoked on relevant account actions.
  Expiry of a credential or link is not the same as immediate deletion of all
  database rows. There is no general scheduled data-retention/privacy-policy
  management system yet.
- Permanent link deletion retains reserved identifiers, preventing takeover
  of old short URLs. Backups may still contain previous records; preserve
  backup confidentiality and apply your retention policy. No access logs are
  collected by the standard Apache virtual host, but proxy, error and
  infrastructure logs must be configured and protected separately.

If you are evaluating this software with other people later on, agree how
reports will be handled, what data is processed and retained, who can access
it, and how deletion/restore affect it before using real data.

## Remaining safeguards

| Work | Goal |
| --- | --- |
| [#30 URL reputation](https://github.com/hcuk94/phurl-ng/issues/30) | Local denylist implemented; provider adapter inactive pending cache, worker, rechecks and licensing/privacy review. |
| [#32 Abuse/moderation](https://github.com/hcuk94/phurl-ng/issues/32) | Manual quarantine and reporting implemented; retention, automated escalation and appeals workflow remain. |
| [#33 Abuse limits](https://github.com/hcuk94/phurl-ng/issues/33) | Account, source and instance limits implemented; risk-triggered challenges remain. |
| [#36 Private stats/preview](https://github.com/hcuk94/phurl-ng/issues/36) | Separate statistics access and safe destination preview. |
| [#20 Modular auth](https://github.com/hcuk94/phurl-ng/issues/20) | Configurable authentication providers. |

The experimental [Web Risk adapter](remote-reputation.md) is not configured
or invoked by runtime. Full URL disclosure, caching, freshness, licensing,
cost and explicit operator opt-in are prerequisites. No live provider calls
are made in current tests. No detector can certify all destinations as safe.

## Reporting vulnerabilities

Use the repository's [security policy](../SECURITY.md), not a public issue
with exploit details, credentials or private user data. Reproduce on your own
isolated test environment. Keep review/monitoring of the exact build's
dependencies and test results separate from a declaration of safety. CI,
code scanning and image scanning reduce risk. [Security gates](security-gates.md)
block high/critical findings unless an explicitly approved, scoped and expiring
exception applies. Passing scans cannot guarantee the
service is secure or appropriate for production.
