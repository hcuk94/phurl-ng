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
- The create endpoint and authenticated stats share an hourly account
  quota (default 250). Anonymous browser creation, if explicitly enabled,
  currently shares one anonymous quota. Login, registration and password
  paths have separate attempt limits. This is **not** comprehensive
  distributed-abuse prevention. Keep proxy protection in place. Behind
  a reverse proxy, the app currently sees the transport source address,
  not guessed forwarded headers. See [deployment](deployment.md).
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
  region lookup were disabled. A syntactically valid URL can still be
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
its hostname as plain text in **Site Administration → Link moderation** by exact short code/alias. Enter a reason and confirm quarantine or reactivation. Quarantine blocks redirects, protected access and stats while preserving the owner, destination, expiry, password and click count. Reactivation is subject to normal eligibility; it never resurrects expired/deleted links. Default reuse of a quarantined unprotected link rejects with HTTP 403/code 12; the policy remains per-link (not a destination-wide ban). The latest 100 audit events show UTC, actor and reason. Do not include personal details in reasons. The public Report abuse footer accepts an exact short code/alias, category and optional bounded details. Missing/deleted identifiers receive neutral confirmation; reports do not automatically affect links. Administrators review then resolve reports with actor, UTC and reason; quarantine/reactivation remain separate actions. Limits are five submissions per direct source and 100 instance-wide per 15 minutes, and 10,000 retained reports including resolved; when full the service refuses reports instead of silently dropping them. Publish a separate urgent local abuse contact and define retention/access procedures. Current code has no automated reputation service or automatic purge. See [schema lifecycle](schema-migrations.md).

For a link that should simply expire, the owner can set an expiry (UTC) from
its stats page. Owners can recover expired, undeleted links through Edit
expiry in My URLs; expiry is not a moderation action and should not be used
as a substitute for moderation. Editing expiry/password happens **after creation**, so a newly
created link is initially public; [#35](https://github.com/hcuk94/phurl-ng/issues/35)
tracks atomic creation controls. Avoid real secrets or sensitive destinations.

For permanent removal, an administrator can choose **Site Administration →
Site URLs**, find the exact short code/custom alias, select Delete and confirm
the destination and action. Deletion clears the destination, owner,
password and click records and deliberately reserves the code and optional
alias so they cannot be reassigned. It is irreversible through the app;
don't use it as a temporary quarantine. Suspending the responsible account
alone does not stop its existing redirects. Moderation history is retained after permanent deletion; document any additional decision context privately without disclosing report contents or destination credentials. Only perform permanent actions on links you are
authorized to moderate.

## Privacy and retention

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

## Planned safeguards, not current features

| Work | Goal |
| --- | --- |
| [#30 URL reputation](https://github.com/hcuk94/phurl-ng/issues/30) | Privacy-conscious screening at creation and periodic rechecks, provider outage policy and safe handling of unknown verdicts; no direct untrusted destination fetching. |
| [#32 Abuse/moderation](https://github.com/hcuk94/phurl-ng/issues/32) | Operational retention/purge, escalation and appeals workflow improvements (public reporting, reversible quarantine and audits implemented). |
| [#33 Abuse limits](https://github.com/hcuk94/phurl-ng/issues/33) | Fair per-source, per-account and global controls. |
| [#35 Create with protection](https://github.com/hcuk94/phurl-ng/issues/35) | Validate password and expiry as part of the create transaction. |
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
