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
