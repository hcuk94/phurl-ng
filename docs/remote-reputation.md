# Experimental remote URL reputation adapter

**Not enabled or integrated into the running application.** This is an initial
adapter for use by a future cached screening worker. No Google Web Risk calls
are made by the Phurl app, either on creation or redirect, and no live requests
are made in the automated tests. The local denylist remains independent.

The provider-neutral contract in `includes/WebRiskLookup.php` distinguishes a
positive threat match, no match, disabled configuration, unsupported input and
unavailable screening. A no-match response is **not** a declaration of safety.
Only a positive match carries the provider's positive-cache expiry and threat
categories. Pending is a future orchestration state, not a provider verdict.

## Security and privacy boundary

The experimental Google Web Risk Lookup adapter requires an explicit
`allowFullUrlDisclosure=true` constructor argument and a private API key.
There is intentionally no runtime environment variable or UI switch at this
stage. It sends the full HTTP(S) destination to Google's fixed HTTPS Lookup
endpoint, including paths, query parameters and fragments. These may contain
private information, authentication tokens or signed links. It never visits
the destination. The full URL is percent-encoded as query data, the API key
is sent in an authentication header, redirects and implicit system proxies are
disabled, TLS certificate checks remain enabled, and there are bounded
connect/overall timeouts and response sizes. Provider errors are not echoed
or logged with raw URL, response or credentials. Tests use synthetic
`.invalid` addresses and a fake transport, not a Google test URL or key.

Before enabling the integration, the deployment operator must decide whether
this disclosure is appropriate, notify users and obtain any required consent,
review applicable privacy/data-processing requirements, restrict the API key
to the Web Risk API and suitable client restrictions, store the credential
outside source control and prevent sensitive query/header logging in any
infrastructure telemetry. Those operating private/confidential link shorteners
may prefer the separate hash-based Web Risk Update API.

## Licensing, limits and activation checklist

This is a Google Cloud service, separate from Phurl's source license. Operators
must enable an eligible project, comply with the Google Cloud terms and
service-specific Web Risk terms, and check pricing and quotas for their
use case; do not assume all commercial requests are free. Google notes its
lists can miss harmful URLs or incorrectly classify safe ones. Operator-facing
and user-facing warnings must meet the applicable freshness, attribution and
advisory requirements before production activation.

Required follow-up under #30:

- Durable, expiry-aware local positive-threat cache checked before calling
  the Lookup API. The provider explicitly requires a local cache. Expired
  results must not be treated as fresh; this adapter conservatively truncates
  fractional expiry to whole seconds. No-match responses have no provider
  expiry; define a bounded rescreen policy, not a permanent safe status.
- Design a persisted pending/available/unavailable screening lifecycle and
  idempotent, rate-limited worker, with retry/backoff and review workflow.
  Required screening must fail closed for unverified or stale results,
  including pre-existing links. Never call a remote service on the hot
  redirect path.
- Operator-specific opt-in and privacy/terms controls, moderated abuse
  handling and clear limitations, and integration/regression tests with
  injected fake transport. Confirm actual live-provider interoperability in
  a separate authorized non-production environment before enabling it.

Official references:
- [Lookup API](https://docs.cloud.google.com/web-risk/docs/lookup-api)
- [Lookup API response contract](https://docs.cloud.google.com/web-risk/docs/reference/rest/v1/uris/search)
- [Required caching and expiry](https://docs.cloud.google.com/web-risk/docs/caching)
- [Privacy and tradeoffs](https://docs.cloud.google.com/web-risk/docs/overview)
- [Google Cloud API key best practices](https://docs.cloud.google.com/docs/authentication/api-keys-best-practices)
- [Google Cloud Web Risk pricing](https://cloud.google.com/web-risk/pricing)
- [Quotas](https://docs.cloud.google.com/web-risk/quotas)
- [Google Cloud service-specific terms](https://cloud.google.com/terms/service-terms)

## Proposed privacy-first worker and cache (not implemented)

Prefer the separate Web Risk Update protocol over the full-URL Lookup experiment
above for public deployments. A local list of hash prefixes allows most
checks to complete locally. Only matching prefixes would require confirmation
from the provider. No full URL, query string or fragment should be transmitted
in Update mode. Hash prefixes are still derived from potentially sensitive
destinations, may be correlated or guessed and are not anonymisation; review
and disclose this traffic before enabling anything. Do not fall back silently
to full-URL Lookup.

### Provider contract and list management

- Keep the existing local deny policy authoritative and independent of remote
  intelligence. An explicit local deny or moderation quarantine always wins;
  a no-match Remote result must never override it or assert safety.
- Define protocol/version/category scopes and separate URL canonicalisation
  from Phurl's redirect safety policy. Implement published hashing and
  host-suffix/path-prefix derivation exactly, using bounded inputs and official
  canonicalisation test vectors plus synthetic Unicode, IP, path and query
  cases. Never resolve DNS or visit a submitted URL. An unsupported or ambiguous
  input stays unavailable rather than being treated as unlisted.
- Refresh each threat-list snapshot or diff locally in a bounded, isolated
  worker. Validate encoding, entry counts, ordered additions/removals, checksum
  and version token before atomically swapping a complete generation; readers
  must not see a partly updated list. Honour the provider's recommended next
  update time; define and document maximum list age, size and outage behavior.
  A corrupt, never-initialised or over-age list yields unavailable.
- For a matching local hash prefix only, consult the private cache and submit
  the prefix with explicitly requested applicable threat types on a miss.
  Validate every returned full hash, category, expiry and relationship to the
  requested prefix; compare locally against the complete candidate hash, not
  merely a shared prefix. Malformed, oversized, timed out, rate-limited or
  incomplete responses yield unavailable, never no-match. A lookup's returned
  full hashes and list snapshots are restricted intel, not analytics/export
  content.

### Cache and rechecks

- Use durable scoped rows keyed by provider/protocol version, threat type and
  full hash (positive) or prefix (negative); where a response covers a set of
  threat types, record the exact scope. Follow provider-defined positive
  `expireTime` and negative `negativeExpireTime`. Consult positives before
  negatives; an expired positive requires fresh confirmation even if a prefix
  has an unexpired negative cache. Never let another category, generation or
  protocol's no-match mask a positive. Batch cache changes atomically with
  strict expiry and short bounded cleanup. Reconcile cache invalidation with
  generation swaps and provider rules; never extend provider cache freshness
  because of outages, restarts or clock anomalies.
- Persist per-link screening state, generation and bounded next-check timestamp,
  not a raw URL copy. Read existing destination only within authorised worker
  scope; use a generation/revision or keyed fingerprint to reject stale worker
  results after an edit or deletion. Pending, unavailable, first no-match,
  positive match and stale are distinct. No-match means only currently
  unlisted in the configured sources. Use provider expiry and list freshness
  together with a locally reviewed maximum verdict age, plus a jittered
  periodic recheck schedule. Never make network calls on redirect, password
  or statistics requests. Existing links require deliberate operator staging:
  in required mode retire or hold stale/unverified links on a neutral page,
  and never lift quarantine automatically on a subsequent no-match.
- Queue claims, bounded concurrency and compare-and-swap updates must be
  transactional and idempotent. Cache or deduplicate repeated outstanding keys,
  set per-source/account/global quotas in concert with #33 and enforce a
  separate provider call budget per time window. Retry with jitter and bounded
  exponential backoff and honour retry guidance; alert on stalled workers,
  stale list, quota exhaustion, and sustained provider failures. Budget
  depletion or inability to verify is a neutral pending/unavailable outcome,
  not approval. Prefer a fixed worker identity and restricted egress; no
  customer-facing provider errors.

### Operator boundary and verification before activation

- Default off and leave anonymous creation disabled unless the operator
  deliberately enables it. Review provider terms, pricing and service-specific
  usage limits, privacy disclosures, any required consent and data-processing
  terms, and warning attribution/content. Keep keys outside the DB/source or
  logs in scoped secret storage, rotate/revoke safely. Support a deliberately
  configured restricted egress proxy only after its trust, authentication and
  TLS behavior are reviewed; if one is required but absent or broken, fail
  closed. No automatic use of environment proxy or direct egress fallback.
- Keep query strings, hashes/prefixes, API keys, provider bodies, worker payloads
  and raw error text out of user-visible errors and ordinary telemetry. Restrict
  threat cache and worker state access; define bounded TTL/purge and backup
  handling by provider terms and minimum-needed retention. Never store another
  copy of destinations solely to screen them; deleting a link removes its
  job/state while shared cache retention follows its separate policy. Use
  aggregate counters and timestamps for health and cost monitoring.
- First qualify strict hash canonicalisation, atomic list-diff/checksum/version
  failure, positive/negative expiry and collisions, stale reads, concurrency,
  update/delete races, disabled and unavailable providers, budget/timeout/
  retry/clock failures, privacy/log redaction, and untouched local deny and
  moderator decisions. Use synthetic keys, lists, fake transport and injected
  clocks. Follow with isolated integration fixtures for link creation/redirect/
  recheck/quarantine, migration and restore and a bounded performance check.
  No actual provider request, real credential, billable call or deployment in
  this PR. Actual interoperability and provider consent decisions must be
  explicitly reviewed later.

Additional provider references:
- [Update API](https://docs.cloud.google.com/web-risk/docs/update-api)
- [Canonicalisation and hash expressions](https://docs.cloud.google.com/web-risk/docs/urls-hashing)
- [Hash search cache requirements](https://docs.cloud.google.com/web-risk/docs/caching)
