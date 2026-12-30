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
- The create endpoint and authenticated stats share an hourly registered
  account quota (default 250), with separate guest per-source (20), guest
  global (1,000) and instance (10,000) ceilings. Login, registration and
  password paths have independent attempt limits. This is **not** comprehensive
  distributed-abuse prevention; keep proxy protection in place. The app uses
  the web server’s source address, not guessed forwarded headers. See
  [rate limits](rate-limits.md) for the fixed UTC window and peer/privacy rules.
- A normal account lists/manages its own links. Administrators can list
  site-wide links, quarantine or reactivate an individual link with an audit reason, and permanently delete an unwanted link. Administrators
  can create privileged accounts, promote or demote other eligible accounts
  with password reauthentication, and suspend eligible users. Self-modification
  through user administration and changes to the reserved anonymous account
  are rejected. Suspension disables account sign-in/API access but **does
  not automatically quarantine the account's existing short URLs**.
- Redirects validate allowed destination syntax. HTTP(S) is enabled by default;
  executable schemes and credentials in destination URLs are rejected.
  An operator can opt in to a single plain ASCII `mailto:` recipient with
  `PHURL_ALLOW_MAILTO=1`; percent escapes, additional recipients, message
  headers and other external handlers remain unsupported. Turning the
  setting off disables resolution of stored mail links. Phurl never sends
  mail or contacts the destination to resolve a link. A scheme-less web address receives an
  HTTPS scheme. The shortener's own hostname is rejected. The server is
  not a destination crawler: legacy external preview, URL checking and
  external region lookup were disabled. A syntactically valid URL can still be
  deceptive, compromised or malicious.
- The redirect is temporary (HTTP 302, no-store), not a permanent redirect
  cache. Keep caches and intermediate proxies from bypassing expiration or
  password changes or moderation. Unknown/deleted/expired/quarantined links return 404; private
  statistics also deliberately return a non-disclosing 404.
- Password-protected link destinations and statistics require special care:
  the redirect password gates access to the destination, and its statistics
  require the owning account. It is not encryption of the stored destination;
  administrators can see destination URLs in the site-wide URL list and the
  database operator has access. There is no separate private-statistics
  setting for otherwise public links yet.

## Handling an unsafe or unwanted link during evaluation

Use synthetic reports and links only. Do not click or contact a suspected
malicious destination to investigate it. Inspect the stored destination and
its hostname as text in **Site Administration → Link moderation** by exact
short code/alias. Enter a reason and confirm quarantine or reactivation.
Quarantine blocks redirects, protected access and stats while preserving
the owner, destination, expiry, password and click count. Reactivation
remains subject to ordinary eligibility; it never resurrects expired or
deleted links. Default reuse of a quarantined unprotected matching link
returns HTTP 403/code 12. This is a per-link policy, not a destination-wide
ban. The latest 100 audit events show UTC, actor and reason. Do not include
personal details in reasons.

The independent optional [local DNS host denylist](local-reputation.md)
blocks matching DNS hosts/subdomains during creation and resolution, without
fetching or resolving destinations. Literal IPs and allowed non-web schemes
are outside that list; malformed nonempty policy fails closed. There is no
remote reputation service yet. The public report form accepts an exact short code/alias, category and optional bounded details. Missing/deleted identifiers receive neutral confirmation; reports do not automatically affect links. Administrators review then resolve reports with actor, UTC and reason; quarantine/reactivation remain separate actions. Limits are five valid submissions per normalized direct source and 100 instance-wide per fixed UTC 15-minute window; a source denial does not consume instance budget. The 10,000 retained-report cap refuses all further reports until operators free capacity. Publish a separate urgent local abuse contact. See [report maintenance](abuse-report-maintenance.md) for explicit archive/prune procedures (no automatic purge), and [schema
lifecycle](schema-migrations.md) for the required v3 upgrade before serving
this release and the quarantine-preserving rollback boundary.

For a link that should simply expire, the owner can set an expiry (UTC) from
its stats page. Owners can recover expired, undeleted links through Edit
expiry in My URLs; expiry is not a moderation action and should not be used
as a substitute for moderation. Active accounts can set optional password and
future UTC expiry at creation, before the first redirect. On dynamic creation
errors the form retains protection for correction or retry instead of silently
clearing it; check the intended settings explicitly if restarting the form.
Avoid real secrets or sensitive destinations.

For permanent removal, an administrator can choose **Site Administration →
Site URLs**, find the exact short code/custom alias, select Delete and confirm
the destination and action. Deletion clears the destination, owner,
password and click records and deliberately reserves the code and optional
alias so they cannot be reassigned. It is irreversible through the app;
don't use it as a temporary quarantine. Suspending the responsible account
alone does not stop its existing redirects. Moderation history is retained after permanent deletion; document any additional decision context privately without disclosing report contents or destination credentials. Only perform permanent actions on links you are
authorized to moderate.

## Setting up an abuse contact and review process

Before a supported public deployment, publish a monitored, instance-specific
abuse contact on a page that visitors can reach independently of a short
link. Make that contact easy to find from the service homepage or operator
website. Explain how urgent reports and appeals are handled, including
realistic response expectations, without promising round-the-clock coverage
unless you actually provide it. The project vulnerability contact in
`security.txt` is not the operator's abuse mailbox. The built-in report
form does not collect contact details, issue a public report identifier,
send an acknowledgement email, or provide a public status lookup.

For an ordinary report, ask for the short code or custom alias, category
and a brief factual explanation. Do not solicit the destination URL,
password, credentials, personal information or contact details in the
report form. For urgent matters or when intake is unavailable or at
capacity, direct visitors to the separately published operator contact.
For an appeal, use that same contact and ask for the affected short code
and concise reasons for reconsideration. Do not ask for credentials or
send the reporter private details about an account, destination or another
reporter. If a reply is needed, handle correspondence outside Phurl-ng
under the operator's own access and retention policy.

In **Site Administration → Abuse reports**, review pending reports regularly.
Treat allegations as unverified; inspect the stored destination as text
without visiting or fetching it. Mark the report reviewed with a short
reason. If action is appropriate, use **Link moderation** separately to
quarantine the exact link, record a minimal decision reason, and then
resolve the report when the investigation is complete. A resolved report
does not itself quarantine, reactivate or delete anything. For an appeal,
reconsider the evidence and, if appropriate, reactivate the link through
Link moderation with a new audit reason. A reactivated link must still
satisfy the ordinary password, expiry and destination-policy requirements.
Deleted links cannot be reinstated. The application has no built-in appeal
queue or notification system.

Document who can review reports, approve permanent removal, reconsider
decisions and access the retained records and backups. Set an operator-owned
retention interval, monitor the queue count and schedule a regular review
of resolved records. Use the explicit [archive/prune procedure](abuse-report-maintenance.md)
only after a verified backup and rehearsal; unresolved cases are kept,
and pruning eligible resolved reports does not remove moderation history.
Archives and backups can contain sensitive submitted text even after the
working queue is pruned. Restrict access, protect them at rest and apply
your own documented retention policy to those copies too. A restore can
reintroduce previously pruned data; assess that against your policy before
resuming service.

## Privacy and retention

- Short links store the destination, including any path/query/fragment, as
  entered. Unprotected link stats reveal the destination and counts to
  anyone with the stats URL. Do not create links for secret-bearing URLs,
  personal tokens, documents with private share tokens, or internal systems.
  Do not include such data in bug reports.
- New clicks default to Unknown; optional [offline country attribution](country-attribution.md)
  looks up a coarse country locally, using the transport address by default
  or a standard client IP header from exact trusted proxy peers. No raw
  visitor IP is stored in analytics or sent to an external lookup service; third-party charts are
  not used. Historical country aggregates may be displayed if already present. Counts are visits, not unique people;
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
  collected by the bundled internal Nginx frontend, but proxy, error and
  infrastructure logs must be configured and protected separately.

If you are evaluating this software with other people later on, agree how
reports will be handled, what data is processed and retained, who can access
it, and how deletion/restore affect it before using real data.

## Planned safeguards, not current features

| Work | Goal |
| --- | --- |
| [#30 URL reputation](https://github.com/hcuk94/phurl-ng/issues/30) | Extend the optional local host denylist with privacy-conscious configurable screening, periodic rechecks and outage behavior; no direct untrusted destination fetching. |
| [#183 Pending-report warning](https://github.com/hcuk94/phurl-ng/issues/183) | Proposed warning for links awaiting review; current report intake, manual quarantine, audits and explicit retention maintenance are already implemented. |
| [#33 Abuse limits](https://github.com/hcuk94/phurl-ng/issues/33) | Risk-triggered challenge and broader abuse controls beyond the implemented fair quotas. |
| [#36 Private stats/preview](https://github.com/hcuk94/phurl-ng/issues/36) | Separate access to statistics from redirect protection, safe destination preview. |
| [#20 Modular auth](https://github.com/hcuk94/phurl-ng/issues/20) | Replace built-in account authentication with configurable providers. |

No provider or detector can certify all destinations as safe. Any future
integration must identify exactly which data is sent to an external service
(full URLs can disclose embedded secrets), respect provider licensing and
budget, bound network requests and define failure/outage behavior. Wait for
reviewed implementation and tests; no provider credentials or reputation
settings should be assumed available now.

## Reporting vulnerabilities

Use the repository's [security policy](../SECURITY.md), not a public issue
with exploit details, credentials or private user data. Reproduce on your own
isolated test environment. Keep review/monitoring of the exact build's
dependencies and test results separate from a declaration of safety. CI,
code scanning and image scanning reduce risk but cannot guarantee the
service is secure or appropriate for production.

## Browser policy and vulnerability reporting

Application HTML sends a restrictive same-origin Content Security Policy,
including no inline scripts or styles, DENY framing, an explicit permissions
policy restricting unused browser capabilities, no-referrer and nosniff.
Use HTTPS in production; configure Strict-Transport-Security at your own
HTTPS terminator after verifying the full HTTPS deployment. The app does not
infer HTTPS from an untrusted forwarded header or advertise HSTS on HTTP.

Both bundled web runtimes serve `/.well-known/security.txt` with the project
private vulnerability reporting link. It is for software vulnerabilities,
not abuse or disclosure of a specific installation's private data. Operators
should publish their own valid contact and expiry for instance-level matters
according to RFC 9116, and review the expiry before deploying future releases.
For other web servers allow only this exact path; do not expose the whole
source tree or dotfile directory.


## Preventing loops through alternate local names

The configured site host and its conventional www counterpart are treated
as the same shortener, ignoring case, a single trailing dot and port. Set
`PHURL_SITE_ALIASES` to a comma-separated list of any other exact hostnames
or canonical address literals that serve this instance (no scheme, path,
port or wildcard; IPv6 must be bracketed). Both bundled Compose files pass
this setting to the app. Unknown aliases cannot be discovered without DNS
or network requests, which the application deliberately never makes.
A malformed alias setting fails closed. Stored links to these hosts remain
manageable but are not redirected; the API and historical importer refuse
new self-referential destinations. No trust is placed in the incoming Host
or forwarded headers. This is not multi-domain link creation support.

## Best-effort click accounting under load

The app records coarse counters, not individual visit records. Each app
instance shares a small counter in its local temporary filesystem across
workers. By default it admits at most 100 database write attempts per wall
clock second, shared on a first-come basis across successful redirect traffic on that
instance (not a per-visitor identity or fairness guarantee). Set
`PHURL_ANALYTICS_WRITES_PER_SECOND` to an integer from 1 to 1000 to tune it,
or 0 to disable new counts. An invalid value disables count writes. Operator
settings never affect eligibility or the HTTP redirect itself.

Calls beyond the budget, unavailable or busy local storage and database
write failures are deliberately dropped, not queued, retried or extrapolated.
The single counter is reset on the next second and can disappear at restart;
there is no durable per-visit queue. Each successful admitted write uses the
existing atomic aggregate, with a 250 ms MariaDB statement budget and a
one-second row-lock limit. These are database execution limits, not end-to-end
network latency guarantees. The customer's public redirect should still work
when the analytics write fails, while failures of essential link lookup or
security policy still fail closed. HEAD never counts. Totals are exact for
successfully committed increments, but can be lower than traffic under
contention or overload. No visitor identifier, fingerprint or IP is added.

Each replica has its own budget; size per-instance limits conservatively to
fit shared database capacity. Use a local writable private temporary
filesystem for each application instance (the bundled app already provides
one). The counter has constant size and contains only a second and count;
there is no new database schema, queue, external service or retention job.


## Managing unavailable links

A policy block does not erase a stored link. The owner can find it in My URLs
and use **Edit expiry / password** to change or remove its protection even
when the public redirect or statistics page is unavailable. The management
page shows the destination as escaped text, not an external link, and
explains its unavailable status. Site administrators may inspect and
delete other accounts' links in Site URLs, but cannot reset their passwords
or expiry. Management writes never override destination safety or revive a
deleted identifier; password hashing shares a bounded per-account budget
across both settings entry points. No destination is visited or fetched.
