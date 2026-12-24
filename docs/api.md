# Using Phurl-ng and its HTTP API

Scope: the 0.1.0 development preview. Use a fresh private test deployment,
not real personal or customer URLs. Setup and local HTTPS are described in
[deployment.md](deployment.md). For privacy and abuse boundaries see
[operator-security.md](operator-security.md).

## Browser workflow

1. Open the configured HTTPS origin and sign in using the administrator
   or a permitted normal test account. Sign-up and anonymous creation are
   disabled initially. If sign-up is enabled by an administrator, create a
   normal account; use unique credentials and a controlled test address.
2. Paste a test destination (for example
   `https://destination.example.invalid/manual`) and choose **Shorten**.
   HTTP and HTTPS are supported by default; a bare hostname receives HTTPS.
   With explicit operator setting `PHURL_ALLOW_MAILTO=1`, a single plain
   ASCII email recipient is permitted with no percent escapes, additional
   recipients or message headers. Other external schemes are not supported.
   Phurl validates destination syntax, not safety or availability.
3. Open **Shortening options** if you want a different format: consecutive,
   random or custom alias. The configured site mode is already selected.
   Custom aliases are case-sensitive, 1–40 characters. Use ASCII letters,
   digits, underscores and interior hyphens; start/end with a letter, digit
   or underscore. Reserved application route names and existing identifiers
   cannot be chosen.
4. The result shows the original address and short URL. Follow or copy it
   only when you know its destination. Add `-` to the end of the short-link
   path to view stats (e.g. `/manual-test-`), or choose View Stats.
5. Under **My Account → My URLs**, search by exact code/alias or a literal
   substring in the original URL, page through your results, open stats,
   or permanently delete a link (with confirmation). Deletion does not
   release the alias to another account.

The primary shorten form also works using a regular browser POST without
JavaScript; the dynamic result and clipboard helpers use JavaScript.
Bookmarklets, where supported by your browser, prepare a shortening form;
they don't silently create a link. Always check the prefilled destination
before submitting. The actual short link redirects with HTTP 302 and
Cache-Control: no-store. The browser follows the destination (or invokes its mail handler for an
allowed mail link); Phurl does not send email or fetch the destination.

### Expiry and password settings

If you own an active link, open its stats page and edit expiry
(UTC date and time; leave blank for no expiry). You can set/replace a link
password of 12–512 bytes, or explicitly confirm removing protection.
Visitors to protected links must enter its password, and only the owning
account can view that link's statistics. Site administrators still have
access to the full site-wide URL listing; protection is not encryption from
operators. The first-public-then-edit flow means **not** to use sensitive
destinations; creation with password/expiry in one transaction is not yet
supported (see [#35](https://github.com/hcuk94/phurl-ng/issues/35)).
A past expiry disables the redirect and stats. The owner of an expired,
undeleted link can use **Edit expiry** in My URLs to clear the expiry or
set a new future date. The identifiers, password, destination and counts
are preserved; permanently deleted links cannot be recovered. Expiry changes do not override administrator quarantine.

Non-protected stats expose the original destination and aggregate click
counts. Expired, deleted, quarantined and private-to-other-account stats are deliberately
unavailable. No separate stats privacy option is available yet. New click
counts are not geolocated; region counts only reflect known historical data
or the Unknown region. Clicks do not distinguish unique people from bots.

### Account and administration boundaries

| Account | Actions |
| --- | --- |
| Visitor | Follow active links, enter a link password if needed, inspect unprotected stats, and submit a public abuse report. Browser link creation only if separately enabled; anonymous links have no normal owner-management workflow. |
| Active normal account | Create links and manage its own links/settings/deletions, including expiry recovery. Use Developer API credentials and change own account password. |
| Site administrator | Normal account actions plus all-site URL listing and deletion, reversible link quarantine, abuse report review/resolution, site settings, user administration and explicit release check. Site URL listing exposes destination URLs, including protected ones. |

Site administrators use **Site Administration → Site Users** for paginated
listing, eligible normal-user suspension/reactivation, and eligible
administrator creation, promotion or demotion. Role/administrator-creation
actions require explicit confirmation and the acting admin's current
password; new administrator passwords are at least 16 characters. Self
role/suspension changes and changes to the reserved anonymous account are
not offered. Account suspension disables login/API use, but is not a link
quarantine. Public abuse reports are not link-create API requests. The report form accepts only short code/alias, category and optional bounded details; it returns a neutral confirmation. Administrators manually review then resolve reports without automatically modifying a link. See [operator security](operator-security.md). Sign-in can be temporarily rate limited. Normal account details
other than password are currently read-only; see
[#21](https://github.com/hcuk94/phurl-ng/issues/21) for the planned improvement.

## HTTP API (form-encoded create, JSON stats)

Use the configured canonical HTTPS origin and a trusted certificate. These
are the current `/api/create.php` and `/api/stats.php` endpoints, not a
versioned REST API. On **My Account → Developer**, use **Generate / replace
API key** and save the key securely when displayed. A new key invalidates
the old one; a password change/reset revokes the key too. API ownership is
independent of secret rotation: replacing the key does not remove your links.

A normal authenticated API request supplies:

```http
Authorization: Bearer YOUR_PRIVATE_API_KEY
```

The generated token is exactly 64 lowercase hexadecimal characters. Do
not send it as a query parameter, in a request body, in a URL, or in
screenshots/debug logs. API keys grant the same account's API access even
when the site-level anonymous browser creation setting is disabled.
Bearer access must be from a non-suspended account; the internal anonymous
account is not a bearer account.

Below is a Bash session for the synthetic deployment; only substitute the
local trusted hostname and the secret you generated for that instance.
Read the key without terminal echo, keep a temporary Authorization file
owner-only to avoid a literal credential in shell history or arguments, and
remove it at the end. Do not run this with shell tracing or verbose HTTP
header output. If using a private CA, configure curl's CA bundle as described
in the [deployment guide](deployment.md).

```bash
origin='https://short.example.invalid'
umask 077
headers=$(mktemp)
read -r -s -p 'Preview API key: ' api_token; echo
printf 'Authorization: Bearer %s\n' "$api_token" > "$headers"
unset api_token
```

### Create a link

`POST /api/create.php` accepts form-encoded input
(`application/x-www-form-urlencoded`). A JSON *response* does not imply a
JSON request body is supported.

| Form field | Required? | Current behavior |
| --- | --- | --- |
| `url` | yes | HTTP or HTTPS destination (up to 4096 bytes after normalization); bare domain receives HTTPS. A destination whose parsed hostname matches the configured site hostname is rejected. Narrow plain-recipient `mailto:` is accepted only with `PHURL_ALLOW_MAILTO=1`. |
| `mode` | no | `default` (site-configured generation), `short` (consecutive), `long` (random), `custom` (requires `a`). |
| `a` | for custom | Desired alias; cannot be combined with `short` or `long`. Supplying an alias without a mode is accepted for older clients. |
| `response` | no | `json` selects JSON; absent/`text` produces plain text. `html` is for the native browser form; machine clients should select JSON or text. |

A default request without an alias can reuse a previous eligible,
unprotected, unexpired link for the same destination and same authenticated
owner. If the matching unprotected link is quarantined, the default reuse returns HTTP 403/code 12 rather than creating or returning a link. Explicit consecutive/random modes generate a new identifier;
cross-owner or anonymous duplicate reuse is not allowed. Recreating with an
already-reserved explicit alias returns a conflict, including after deletion.
Creation-side password, expiry, custom privacy and reputation metadata are
not supported by this endpoint at this revision.

```bash
curl --silent --show-error --fail-with-body \
  -H @"$headers" \
  --data-urlencode 'url=https://destination.example.invalid/api-example' \
  --data-urlencode 'mode=custom' \
  --data-urlencode 'a=api-example' \
  --data-urlencode 'response=json' \
  "$origin/api/create.php"
```

Example first successful response (HTTP 200; JSON `code` values are strings):

```json
{"code":"200","url":"https://short.example.invalid/api-example"}
```

The plain-text success response is the short URL followed by a newline.
Choose a new alias if repeating this example. To test the result without
contacting its synthetic destination, inspect the short-link response with
HEAD:

```bash
curl --silent --show-error --head "$origin/api-example"
```

Expect HTTP 302 and `Location: https://destination.example.invalid/api-example`,
with no redirect following. HEAD requests do not add a click count.

### Read statistics

`GET /api/stats.php` requires a valid Bearer token, not just an authenticated
browser cookie. Supply `alias` (the generated code or exact custom alias).
Optionally supply `locationLimit` (default 5, clamped to 1–100).

```bash
curl --silent --show-error --fail-with-body \
  -H @"$headers" \
  --get \
  --data-urlencode 'alias=api-example' \
  "$origin/api/stats.php"
rm -f "$headers"
unset headers
```

A just-created, custom-alias link with no recorded clicks may return:

```json
{
  "code": "200",
  "url": "https://short.example.invalid/api-example",
  "clicks": 0,
  "location": [],
  "data": {
    "url": "https://destination.example.invalid/api-example",
    "code": "Ab4Qz",
    "alias": "api-example",
    "date_added": "2026-01-01 12:00:00"
  }
}
```

The code/timestamp above are illustrative; the server chooses them.
`url` at the top level is the canonical short URL (custom alias when one is
set). `data.url` is the destination, `data.code` is the internal generated
code, `data.alias` is the custom alias (empty if absent), and `date_added`
is the recorded creation timestamp. `clicks` is the aggregate integer count.
When present, `location` contains rows with `country` and `clicks`; handle
database aggregate values that may be represented as numeric strings.
New clicks are recorded under Unknown location, not forwarded to a third
party. Responses deliberately exclude link password data, owner identifiers,
raw API secrets and visitor IP fields.

Unprotected stats may be read by other authenticated API clients who know
the alias. Protected stats are owner-only, including through the API; site
administrator status alone does not grant access to another protected
link's stats endpoint. It does not prevent site-admin listing/database
access.

### Errors and limits

Check actual HTTP status first, then decode the body according to its media
type. The create API with `response=json` and the main stats error paths
return a string `code` and an array of historical string error identifiers,
for example:

```json
{"code":"409","error":["06"]}
```

| HTTP status | Error | Condition |
| --- | --- | --- |
| 400 | `01` | URL missing (create). |
| 400 | `02` | Invalid destination URL (create). |
| 400 | `04` | Destination is on configured shortener hostname (create). |
| 400 | `05` | Invalid alias or mode combination (create). |
| 401 | `08` | Authentication missing/invalid or account suspended; for create also if CSRF-authenticated browser has no permitted user/anonymous access. |
| 403 | plain response | A browser POST failed CSRF validation. Bearer clients do not need a browser CSRF token. |
| 403 | `12` | Matching link unavailable under site safety policy (quarantined default reuse). |
| 404 | `09` | Stats unavailable: missing, deleted, expired, quarantined or private protected link not owned by this account. |
| 405 | `07` for create | Wrong method; stats uses GET and returns 405 without a structured body. |
| 409 | `06` | Alias already reserved (create). |
| 429 | `11` | Shared account quota exhausted on API create/stats. Independent app/proxy limit failures may produce other response formats. |
| 503 | `06` for exhausted allocation | Allocation could not produce an available identifier; other DB/config outages can return plain errors. |

Malformed form/query field types and low-level failures may return plain
400/503 text rather than the compatibility error envelope. For text create
errors, the body normally contains `error: NN` and a newline. Do not assume
all errors are JSON, that HTTP 429 includes Retry-After, or that a retry on
a network error is idempotent. Respect rate limits and distinguish duplicate
alias conflicts from operational failures.

The configured `api_limit` (initially 250, 1–10000 allowed) is shared between
authenticated stats and creation by each account and resets after an hour
according to the stored quota window. Valid authenticated create/stats
requests can consume quota even when the destination/identifier is then
rejected. Anonymous browser creation shares an anonymous account quota when
enabled; additional source/global abuse controls are planned in
[#33](https://github.com/hcuk94/phurl-ng/issues/33).

The API currently does **not** provide official machine endpoints for
editing/deleting/managing link passwords and expiry. Use the browser UI.
Never automate against internal forms without implementing the browser
session/CSRF rules; a future API version should document any such new surface.

## Verify the documented workflow

The [HTTP smoke tests](../tests/http.sh) exercise bearer creation and
statistics, alias behavior, token rotation, protected-link handling,
native-form fallbacks and security headers with synthetic data. The
[admin link tests](../tests/admin-links.sh) and
[user administration tests](../tests/admin-users.sh) cover ownership,
deletion, paging and account administration. They are wired into the
[CI workflow](../.github/workflows/ci.yml) for isolated PHP and container
environments; the browser workflow exercises an isolated real HTTPS proxy.
The examples in this guide use the same API fields and entry points.
Do not run the fixtures against a live service; they intentionally create
accounts/links and change test settings and credentials.
