# Architecture direction (incremental)

The application intentionally retains its lightweight PHP entry points and existing HTTP behavior. New logic should be independent of HTTP and infrastructure wherever practical; migrate one tested vertical slice at a time instead of a framework rewrite.

## First slice: pure URL input policy

`includes/UrlPolicy.php` holds the pure alias and destination syntax policy (the `Phurl\Links\UrlPolicy` class). Legacy callers keep using the compatibility wrappers in `includes/functions.php`: `valid_alias`, `valid_web_destination`, and `valid_mailto_destination` delegate to the component. `valid_destination` combines web syntax with the existing explicit `PHURL_ALLOW_MAILTO` configuration; mailbox syntax validation is pure, and site-origin validation continues to require an HTTPS web origin. No behavior change, no Composer runtime dependency and no schema changes.

The component does not access the database, a session, or the network, and syntax acceptance does **not** certify a destination as safe. Future reputation and moderation decisions should be separate services that share an eligibility decision at the actual redirect/preview boundaries.

Run `php tests/url-policy.php` without a database for the isolated fixtures. The existing security smoke suite invokes them in CI; existing HTTP and container tests verify integration.

## Next steps

- Extract link persistence and access decisions, keeping existing public entry points stable.
- Introduce explicit interfaces/dependencies for future reputation providers and auth modules. Use a reviewed autoload approach when class count justifies it.
- Design durable migrations and bounded background work before adding stateful features.
- Benchmark redirect/database behavior with synthetic load before changing the hot path.

Keep each PR focused and issue-assigned; record decisions and verify real entry points before extending the architecture. See #45.
