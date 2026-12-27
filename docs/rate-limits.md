# API and shortening rate limits

Anonymous shortening stays disabled by default. Only enable it after configuring a
trusted HTTPS reverse proxy and abuse controls. This is a rate limit, not phishing
screening or a CAPTCHA provider.

Each authenticated API request to create or stats, and each browser submission to
the shortening endpoint, consumes all applicable allowances atomically. The
registered account's Site Admin **API Hourly limit** (default 250) applies to that
account across browser sessions and API token rotations, independent of source
address. Guests share a separate ceiling and have a lower per-source allowance.
All accepted requests also consume the instance ceiling. Invalid authorized requests
can consume quota, to bound processing cost. Requests that hit a ceiling do not
consume any of the other allowances or create new identity buckets.

## Configuration

These values are read from the app process environment. Docker Compose accepts
them as variables in the operator's environment or private .env file.

| Variable | Default | Purpose per UTC hour |
| --- | ---: | --- |
| PHURL_RATE_GLOBAL_LIMIT | 10000 | Combined instance API and shortening ceiling |
| PHURL_RATE_GUEST_GLOBAL_LIMIT | 1000 | Combined guest ceiling, strictly below the instance limit |
| PHURL_RATE_GUEST_SOURCE_LIMIT | 20 | Guest per-source ceiling, also capped by the admin's API Hourly limit |

Values must be integer counts of 1–100000, guest global strictly below instance,
and guest source no greater than guest global. Bad configuration causes these
endpoints to return 503 rather than run without protection. Windows reset at the
next UTC hour; denied requests return HTTP 429 with Retry-After in seconds.
Existing per-account counters from the previous implementation are not carried
into the new shared window on the first deployment.

Adjust these modest defaults after benchmarking. The guest ceiling reserves some
instance capacity for registered users; the registered-user ceiling applies per
account, not per API token. A high registered demand can still exhaust the instance
limit. This fixed-window design is intentionally simple; short bursts at window
boundaries need complementary proxy limits.

## Reverse proxies and privacy

Phurl deliberately uses only REMOTE_ADDR as supplied by the web server. It ignores
Forwarded, X-Forwarded-For and CDN-specific HTTP headers. Different IP spellings
share a normalized bucket; IPv4-mapped IPv6 is treated as IPv4, and IPv6 sources
are grouped by /64. Invalid/missing addresses share one bucket.

If requests arrive through a reverse proxy, all guests using the same peer
address may share one limit. Do not enable arbitrary forwarding-header trust to
avoid this. For deployments requiring distinct guest identities behind a proxy,
operators may configure trusted-proxy resolution at the web-server layer (e.g.
Apache mod_remoteip, restricted to the exact ingress addresses) and block direct
access to the origin. Ensure the ingress overwrites untrusted client headers.
If using [local country attribution](country-attribution.md) with application-level
trusted proxy handling, retain the actual transport peer in REMOTE_ADDR.
Country attribution does not modify rate-limit identity. In legacy offline_proxy
mode keep shared application guest buckets and enforce distinct quotas at ingress.
Without appropriate protection the default shared-peer behavior is deliberately safer.
Also rate-limit at the trusted ingress, including unauthorized and non-API
requests; the application-level limiter does not replace infrastructure controls.

Counters use the existing indexed auth_attempts store, with a separate hashed
namespace. No raw source address or bearer token is stored in these counters.
Hashes are pseudonymous, not anonymized. The API quota bounds new accepted
identity buckets within each window; denied requests cannot allocate new source
buckets. Expired counters are removed opportunistically in small batches by API
successful requests (the existing authentication cleanup also removes expired
counters). Cleanup contention can defer cleanup to a later request.
Idle installations may retain expired rows until the next request.

Risk-triggered challenges, reputation screening and operator abuse-response
work remain separate future enhancements. No external destination fetch or
challenge-provider integration is introduced here.
