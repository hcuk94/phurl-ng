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
operators. Set optional protection **before** submitting a new link via
Shortening options → Optional link protection. The final password hash and
future UTC expiry are stored in the creation transaction, before its first
redirect. On dynamic form failure the submitted settings stay in the fields
for a safe retry; on success the password field is cleared. Native-form errors
require you to explicitly re-enter and verify any intended protection. Do
not put secrets into destinations merely because they are protected.
A past expiry disables the redirect and stats. The owner of an expired,
undeleted link can use **Edit expiry** in My URLs to clear the expiry or
set a new future date. The identifiers, password, destination and counts
are preserved; permanently deleted links cannot be recovered. Expiry changes do not override administrator quarantine.

Non-protected stats expose the original destination and aggregate click
counts. Expired, deleted, quarantined and private-to-other-account stats are
deliberately unavailable. No separate stats privacy option is available yet.
New clicks default to Unknown; operators may explicitly enable [offline
country attribution](country-attribution.md) at a trusted ingress. Clicks
do not distinguish unique people from bots.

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

## HTTP API (form-encoded create, JSON stats and owner inventory)

Use the configured canonical HTTPS origin and a trusted certificate. These
are the current `/api/create.php`, `/api/stats.php` and `/api/links.php`
endpoints, not a versioned REST API. On **My Account → Developer**, use **Generate / replace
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
| `expire_date` | no | Future UTC expiry: YYYY-MM-DDTHH:MM[:SS] or YYYY-MM-DD HH:MM:SS. Empty means no expiry. Signed-in account or bearer only. |
| `password` | no | Optional link password, 12–512 bytes, stored as an Argon2id hash before the first redirect. Empty means unprotected. Signed-in account or bearer only. |
| `response` | no | `json` selects JSON; absent/`text` produces plain text. `html` is for the native browser form; machine clients should select JSON or text. |

A default request without an alias can reuse a previous eligible,
unprotected, unexpired link for the same destination, same authenticated
owner and matching expiry. Protected creation never reuses a prior link.
If the matching unprotected link is quarantined, default reuse returns
HTTP 403/code 12 rather than returning or creating a link. Explicit
consecutive/random modes generate a new identifier;
cross-owner or anonymous duplicate reuse is not allowed. Recreating with an
already-reserved explicit alias returns a conflict, including after deletion.
Creation-side password and expiry are supported atomically for active accounts;
custom privacy and remote reputation metadata are not supported at this revision. An optional [local DNS host denylist](local-reputation.md) may reject destinations at creation and resolution.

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
New clicks are recorded as Unknown unless optional trusted offline country
attribution is enabled; no visitor addresses are forwarded for analytics.
Responses deliberately exclude link password data, owner identifiers,
raw API secrets and visitor IP fields.

Unprotected stats may be read by other authenticated API clients who know
the alias. Protected stats are owner-only, including through the API; site
administrator status alone does not grant access to another protected
link's stats endpoint. It does not prevent site-admin listing/database
access.

### List your own links

`GET /api/links.php` requires a valid Bearer token for a non-suspended
account; a browser cookie alone is insufficient. It lists the caller's
own stored, non-deleted records, including protected or expired links.
Even site administrators see only their own records. It does not list
anonymous records and is not a test of redirect eligibility or safety
(for example, a stored link may be expired or blocked by policy).

| Query parameter | Behavior |
| --- | --- |
| `limit` | Optional integer 1–50 (default 20), no leading zeros. |
| `q` | Optional case-sensitive literal code or alias prefix, 1–40 ASCII letters/digits/underscore, and hyphens after the first character; any underscore is literal. Empty or omitted lists all matching records. |
| `cursor` | Optional generated code from the previous `next_cursor`; omit or leave empty for the first page. Keep the same `q` between requests. |

```bash
curl --silent --show-error --fail-with-body \
  -H @"$headers" --get \
  --data-urlencode 'q=api-' --data-urlencode 'limit=20' \
  "$origin/api/links.php"
# Repeat using the returned next_cursor if it is not null.
rm -f "$headers"
unset headers
```

Example (illustrative):

```json
{
  "code": "200",
  "links": [
    {"code":"Ab4Qz","alias":"api-example","date_added":"2026-01-01 12:00:00",
     "expire_date":null,"password_protected":false}
  ],
  "next_cursor": null
}
```

Results are ordered by generated code in binary (case-sensitive) order.
The response excludes destination URLs, owner identifiers, global row IDs,
password hashes, API tokens and visitor metadata. `date_added` is the recorded
creation timestamp and `expire_date` is the stored UTC expiry (null for no
expiry, including the historical zero-date sentinel). `password_protected`
is a Boolean. An empty page is successful with `links: []` and a null
`next_cursor`. A non-null cursor is an exclusive lower bound, not a record
lookup; use it to fetch the next page. The listing is a live inventory, not
a transaction snapshot, so new links can appear or be missed if records
change while paging. Deleted tombstones are never returned.

Each authorized request consumes the same account and instance quota as
the create and stats APIs. Invalid/unknown query fields receive
HTTP 400, error `18`; invalid or revoked credentials and suspended accounts
receive HTTP 401, error `08`. HTTP 429 includes Retry-After. The database
statement is time-bounded because the current schema has no owner index;
a temporary backend timeout or inventory query failure returns HTTP 503,
error `19`, without database diagnostics. Earlier authentication/quota or
connection failures may return plain text 503. This first phase performs
no link mutations or eligibility checks and requires no migration.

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
| 400 | `14`, `15` | Invalid/past expiry or invalid password. |
| 400 | `18` | Invalid, malformed or unknown inventory query field. |
| 403 | `12` | Destination blocked by the optional local DNS-host policy or matching quarantined default-reuse link. |
| 503 | `13` | Local safety policy cannot evaluate the destination or is misconfigured. |
| 403 | `16` | Anonymous request attempts password/expiry protection. |
| 401 | `08` | Authentication missing/invalid or account suspended; for create also if CSRF-authenticated browser has no permitted user/anonymous access. |
| 403 | plain response | A browser POST failed CSRF validation. Bearer clients do not need a browser CSRF token. |
| 404 | `09` | Stats unavailable: missing, deleted, expired, quarantined or private protected link not owned by this account. |
| 405 | `07` for create/inventory | Wrong method; stats uses GET and returns 405 without a structured body. |
| 409 | `06` | Alias already reserved (create). |
| 429 | `11` | Account, guest-source, guest-global or instance quota exhausted. App quota errors include Retry-After seconds; independent proxy limits may differ. |
| 503 | `17` for exhausted allocation | Allocation could not produce an available identifier; other DB/config outages can return plain errors. Older previews used `06` with HTTP 503; clients should accept either code with that status. HTTP 409 with `06` remains an alias conflict. |
| 503 | `19` | Inventory query temporarily unavailable (including statement timeout). |

Malformed form/query field types and low-level failures may return plain
400/503 text rather than the compatibility error envelope. For text create
errors, the body normally contains `error: NN` and a newline. Do not assume
all errors are JSON or that a retry on a network error is idempotent. App
quota HTTP 429 responses include Retry-After; independent proxy limits may not. Respect rate limits and distinguish duplicate
alias conflicts from operational failures.

The configured `api_limit` (initially 250, 1–10000 allowed) is shared between
authenticated stats, inventory and creation by each registered account across token
rotations. A default instance maximum of 10,000 requests, guest ceiling of
1,000 and per-source guest maximum of 20 apply in the same fixed UTC-hour
window; guest source is additionally capped by `api_limit`. Valid authorized
requests can consume quota even when a destination is rejected. A denied
quota request consumes none of its other buckets. See [rate limits](rate-limits.md)
for configuration, trusted peer boundaries and complementary ingress limits.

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
deletion, paging, owner API inventory and account administration. They are wired into the
[CI workflow](../.github/workflows/ci.yml) for isolated PHP and container
environments; the browser workflow exercises an isolated real HTTPS proxy.
The examples in this guide use the same API fields and entry points.
Do not run the fixtures against a live service; they intentionally create
accounts/links and change test settings and credentials.
